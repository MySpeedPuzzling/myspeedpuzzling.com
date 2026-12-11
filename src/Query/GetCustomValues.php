<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\CustomValues;

/**
 * THE reader of players' own values on results (docs/features/custom-fields.md) - the only one, and only ever for
 * the player who is signed in: every statement here is bound to the viewer's id, so a pair partner, another player
 * or a guest can not be handed somebody's values by a caller's mistake. Never joined into a result list, the result
 * detail's query or the API - CustomValuesCoverageTest keeps it that way.
 */
readonly final class GetCustomValues
{
    public const int PICKED_VALUES_PER_FIELD = 60;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The values the viewer picked in their "one of a list" and tags fields on results, each once with how many results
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
    FROM solving_time_custom_values owned
    CROSS JOIN LATERAL jsonb_each(owned.custom_values) AS own_value(key, value)
    CROSS JOIN LATERAL jsonb_array_elements_text(
        CASE WHEN jsonb_typeof(own_value.value) = 'array' THEN own_value.value ELSE jsonb_build_array(own_value.value) END
    ) AS own_item(t)
    WHERE owned.player_id = :viewerPlayerId
        AND own_value.key IN (:fieldIds)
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
     * The viewer's own values on the given results, keyed by solving time id - results without any are left out.
     *
     * @param array<string> $solvingTimeIds
     * @return array<string, CustomValues>
     */
    public function forViewer(array $solvingTimeIds, string $viewerPlayerId): array
    {
        $solvingTimeIds = array_values(array_filter($solvingTimeIds, Uuid::isValid(...)));

        if ($solvingTimeIds === [] || Uuid::isValid($viewerPlayerId) === false) {
            return [];
        }

        $query = <<<SQL
SELECT solving_time_id, custom_values
FROM solving_time_custom_values
WHERE player_id = :viewerPlayerId
    AND solving_time_id IN (:solvingTimeIds)
SQL;

        /** @var list<array{solving_time_id: string, custom_values: string}> $rows */
        $rows = $this->database->executeQuery(
            $query,
            ['viewerPlayerId' => $viewerPlayerId, 'solvingTimeIds' => $solvingTimeIds],
            ['solvingTimeIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        return self::byResult($rows);
    }

    /**
     * Everything the viewer wrote on results, keyed by solving time id - their export: one statement whatever the
     * number of results.
     *
     * @return array<string, CustomValues>
     */
    public function allOfViewer(string $viewerPlayerId): array
    {
        if (Uuid::isValid($viewerPlayerId) === false) {
            return [];
        }

        $query = <<<SQL
SELECT solving_time_id, custom_values
FROM solving_time_custom_values
WHERE player_id = :viewerPlayerId
SQL;

        /** @var list<array{solving_time_id: string, custom_values: string}> $rows */
        $rows = $this->database->executeQuery($query, ['viewerPlayerId' => $viewerPlayerId])->fetchAllAssociative();

        return self::byResult($rows);
    }

    /**
     * @param list<array{solving_time_id: string, custom_values: string}> $rows
     * @return array<string, CustomValues>
     */
    private static function byResult(array $rows): array
    {
        $values = [];

        foreach ($rows as $row) {
            $values[$row['solving_time_id']] = CustomValues::fromStored($row['custom_values']);
        }

        return $values;
    }
}
