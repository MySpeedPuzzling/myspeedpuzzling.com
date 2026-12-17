<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Value\CustomValues;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;

/**
 * THE reader of the owner's own values on collection items (docs/features/custom-fields.md "Collection items") - the
 * only one, and only ever for the player who is signed in: every statement here is bound to the viewer's id, so
 * another player or a guest can not be handed somebody's values by a caller's mistake.
 *
 * Collection pages are often public and their lists are shared between viewers: `collection_item.custom_values` is
 * never selected by a collection page, list, card, the API, a share page, the marketplace or lending - not even for
 * the owner there. CustomValuesCoverageTest keeps it that way.
 */
readonly final class GetCollectionItemCustomValues
{
    public const int PICKED_VALUES_PER_FIELD = 60;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The values the viewer picked in their "one of a list" and tags fields on their collection items, each once with how many items
     * carry it - what a filter by own field offers (docs/features/own-field-filters.md). A tag is folded to lower case
     * (`value`), shown as it is written most often (`label`). Each field's PICKED_VALUES_PER_FIELD most used values.
     *
     * @param list<string> $fieldIds
     * @return list<array{field_id: string, value: string, label: string, n: int}>
     */
    public function pickedValuesOfViewer(array $fieldIds, string $viewerPlayerId): array
    {
        $fieldIds = array_values(array_filter($fieldIds, Uuid::isValid(...)));

        if ($fieldIds === [] || Uuid::isValid($viewerPlayerId) === false) {
            return [];
        }

        $limit = self::PICKED_VALUES_PER_FIELD;

        $query = <<<SQL
SELECT field_id, value, label, n
FROM (
    SELECT
        own_value.key AS field_id,
        CASE WHEN jsonb_typeof(own_value.value) = 'array' THEN lower(own_item.t) ELSE own_item.t END AS value,
        mode() WITHIN GROUP (ORDER BY own_item.t) AS label,
        COUNT(*) AS n,
        ROW_NUMBER() OVER (
            PARTITION BY own_value.key
            ORDER BY COUNT(*) DESC, CASE WHEN jsonb_typeof(own_value.value) = 'array' THEN lower(own_item.t) ELSE own_item.t END
        ) AS place
    FROM collection_item owned
    CROSS JOIN LATERAL jsonb_each(owned.custom_values) AS own_value(key, value)
    CROSS JOIN LATERAL jsonb_array_elements_text(
        CASE WHEN jsonb_typeof(own_value.value) = 'array' THEN own_value.value ELSE jsonb_build_array(own_value.value) END
    ) AS own_item(t)
    WHERE owned.player_id = :viewerPlayerId
        AND own_value.key IN (:fieldIds)
        AND owned.custom_values IS NOT NULL
    GROUP BY own_value.key, CASE WHEN jsonb_typeof(own_value.value) = 'array' THEN lower(own_item.t) ELSE own_item.t END
) picked
WHERE place <= {$limit}
SQL;

        /** @var list<array{field_id: string, value: string, label: string, n: int|string}> $rows */
        $rows = $this->database->executeQuery(
            $query,
            ['viewerPlayerId' => $viewerPlayerId, 'fieldIds' => $fieldIds],
            ['fieldIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        return array_map(
            static fn (array $row): array => ['field_id' => $row['field_id'], 'value' => $row['value'], 'label' => $row['label'], 'n' => (int) $row['n']],
            $rows,
        );
    }

    /**
     * The viewer's own values on the given items of theirs, keyed by collection item id - items without any, and
     * anybody else's items, are left out.
     *
     * @param array<string> $collectionItemIds
     * @return array<string, CustomValues>
     */
    public function forViewer(array $collectionItemIds, string $viewerPlayerId): array
    {
        $collectionItemIds = array_values(array_filter($collectionItemIds, Uuid::isValid(...)));

        if ($collectionItemIds === [] || Uuid::isValid($viewerPlayerId) === false) {
            return [];
        }

        $query = <<<SQL
SELECT id, custom_values
FROM collection_item
WHERE player_id = :viewerPlayerId
    AND id IN (:collectionItemIds)
    AND custom_values IS NOT NULL
SQL;

        /** @var list<array{id: string, custom_values: string}> $rows */
        $rows = $this->database->executeQuery(
            $query,
            ['viewerPlayerId' => $viewerPlayerId, 'collectionItemIds' => $collectionItemIds],
            ['collectionItemIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        return self::byItem($rows);
    }

    /**
     * Everything the viewer wrote on their own collection items, keyed by collection item id - their export: one
     * statement whatever the size of the library.
     *
     * @return array<string, CustomValues>
     */
    public function allOfViewer(string $viewerPlayerId): array
    {
        if (Uuid::isValid($viewerPlayerId) === false) {
            return [];
        }

        $query = <<<SQL
SELECT id, custom_values
FROM collection_item
WHERE player_id = :viewerPlayerId
    AND custom_values IS NOT NULL
SQL;

        /** @var list<array{id: string, custom_values: string}> $rows */
        $rows = $this->database->executeQuery($query, ['viewerPlayerId' => $viewerPlayerId])->fetchAllAssociative();

        return self::byItem($rows);
    }

    /**
     * The viewer's own text of one of their ready-made fields on the given collection items of theirs (a shelf label's
     * "Where it is"), keyed by item id - items without one left out. One statement, the field found by its key.
     *
     * @param list<string> $collectionItemIds
     * @return array<string, string>
     */
    public function standardTextOnItemsOfViewer(string $standardKey, array $collectionItemIds, string $viewerPlayerId): array
    {
        $collectionItemIds = array_values(array_filter($collectionItemIds, Uuid::isValid(...)));

        if ($collectionItemIds === [] || Uuid::isValid($viewerPlayerId) === false) {
            return [];
        }

        $query = <<<SQL
SELECT ci.id, ci.custom_values ->> f.id::text AS text
FROM player_custom_field f
INNER JOIN collection_item ci ON ci.player_id = f.player_id
WHERE f.player_id = :viewerPlayerId
    AND f.standard_key = :standardKey
    AND f.archived_at IS NULL
    AND f.for_collection_items = true
    AND ci.id IN (:itemIds)
    AND jsonb_typeof(ci.custom_values -> f.id::text) = 'string'
SQL;

        /** @var list<array{id: string, text: string}> $rows */
        $rows = $this->database->executeQuery(
            $query,
            ['viewerPlayerId' => $viewerPlayerId, 'standardKey' => $standardKey, 'itemIds' => $collectionItemIds],
            ['itemIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        $texts = [];

        foreach ($rows as $row) {
            if (trim($row['text']) !== '') {
                $texts[$row['id']] = $row['text'];
            }
        }

        return $texts;
    }

    /**
     * The viewer's own numbers over their collection puzzles for their ready-made fields with the given keys (My
     * data's totals: the puzzles with "Missing pieces", the sum of "Price paid") - all they own, or one collection
     * (Collection::SYSTEM_ID = the main one); each puzzle once (in two collections: the larger number). Keyed by the
     * field's key - only the fields the viewer has (in use, for collection puzzles): the sum (none = 0) and how many
     * puzzles hold a number above 0. One statement.
     *
     * @param list<string> $standardKeys
     * @return array<string, array{sum: int|float, positive: int}>
     */
    public function numberTotalsOfViewer(array $standardKeys, string $viewerPlayerId, null|string $collectionId): array
    {
        if ($standardKeys === [] || Uuid::isValid($viewerPlayerId) === false) {
            return [];
        }

        $parameters = ['viewerPlayerId' => $viewerPlayerId, 'keys' => $standardKeys];
        // As GetMyCollectionTotals, the other half of the strip: all = the puzzles the player owns
        $collectionCondition = 'AND ' . OwnedCollectionItem::condition('ci');

        if ($collectionId === Collection::SYSTEM_ID) {
            $collectionCondition = 'AND ci.collection_id IS NULL';
        } elseif ($collectionId !== null && Uuid::isValid($collectionId)) {
            $collectionCondition = 'AND ci.collection_id = :collectionId';
            $parameters['collectionId'] = $collectionId;
        }

        $query = <<<SQL
SELECT per_puzzle.standard_key, COALESCE(SUM(per_puzzle.number), 0) AS total, COUNT(*) FILTER (WHERE per_puzzle.number > 0) AS positive
FROM (
    SELECT f.standard_key, ci.puzzle_id, MAX((ci.custom_values ->> f.id::text)::numeric) AS number
    FROM player_custom_field f
    LEFT JOIN collection_item ci ON ci.player_id = f.player_id
        AND ci.custom_values IS NOT NULL
        AND jsonb_typeof(ci.custom_values -> f.id::text) = 'number'
        {$collectionCondition}
    WHERE f.player_id = :viewerPlayerId
        AND f.standard_key IN (:keys)
        AND f.archived_at IS NULL
        AND f.for_collection_items = true
    GROUP BY f.standard_key, ci.puzzle_id
) AS per_puzzle
GROUP BY per_puzzle.standard_key
SQL;

        /** @var list<array{standard_key: string, total: int|string|float, positive: int|string}> $rows */
        $rows = $this->database->executeQuery($query, $parameters, ['keys' => ArrayParameterType::STRING])->fetchAllAssociative();

        $sums = [];

        foreach ($rows as $row) {
            $total = (float) $row['total'];
            $sums[$row['standard_key']] = [
                'sum' => floor($total) === $total ? (int) $total : round($total, 2),
                'positive' => (int) $row['positive'],
            ];
        }

        return $sums;
    }

    /**
     * The viewer's own earlier texts in the given fields of theirs, across their collection items - what a text input
     * offers as suggestions (OwnValueSuggestions). Keyed by field id, the most used first, then alphabetically; each
     * text once. One statement.
     *
     * @param list<string> $fieldIds
     * @return array<string, list<string>>
     */
    public function textsOfViewer(array $fieldIds, string $viewerPlayerId, int $perField): array
    {
        $fieldIds = array_values(array_map('strtolower', array_filter($fieldIds, Uuid::isValid(...))));

        if ($fieldIds === [] || Uuid::isValid($viewerPlayerId) === false) {
            return [];
        }

        $query = <<<SQL
SELECT entry.key AS field_id, entry.value #>> '{}' AS text, COUNT(*) AS uses
FROM collection_item ci
CROSS JOIN LATERAL jsonb_each(ci.custom_values) AS entry
WHERE ci.player_id = :viewerPlayerId
    AND ci.custom_values IS NOT NULL
    AND entry.key IN (:fieldIds)
    AND jsonb_typeof(entry.value) = 'string'
GROUP BY entry.key, entry.value #>> '{}'
ORDER BY uses DESC, text
SQL;

        /** @var list<array{field_id: string, text: string, uses: int}> $rows */
        $rows = $this->database->executeQuery(
            $query,
            ['viewerPlayerId' => $viewerPlayerId, 'fieldIds' => $fieldIds],
            ['fieldIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        $texts = [];

        foreach ($rows as $row) {
            if (count($texts[$row['field_id']] ?? []) < $perField) {
                $texts[$row['field_id']][] = $row['text'];
            }
        }

        return $texts;
    }

    /**
     * @param list<array{id: string, custom_values: string}> $rows
     * @return array<string, CustomValues>
     */
    private static function byItem(array $rows): array
    {
        $values = [];

        foreach ($rows as $row) {
            $values[$row['id']] = CustomValues::fromStored($row['custom_values']);
        }

        return $values;
    }
}
