<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\CollectionPuzzleIds;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CollectionOrder;

/**
 * Which puzzles are in which of the owner's collections - for the owner alone (the collection filter of their own
 * results, docs/features/collections/solved-puzzles-collection-filter.md). One statement, whatever the number of
 * collections.
 */
readonly final class GetCollectionPuzzleIds
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Only the collections that hold a puzzle, in the owner's order with the main collection at its place
     * (CollectionOrder::withMain()). Every item counts, a finished one too: a solved puzzle of a To do list is "Done"
     * there, and it is what the owner looks for. An organization's collection the player holds is left out - its puzzles
     * are the club's, not the player's (organization-collections.md O2).
     *
     * @return list<CollectionPuzzleIds>
     */
    public function ofOwner(string $playerId): array
    {
        $order = CollectionOrder::sql('collection', 'owner');
        $beforeMain = CollectionOrder::sqlBeforeMain('collection', 'owner');

        $query = <<<SQL
SELECT
    collection.id,
    collection.name,
    collection.type,
    CASE WHEN collection.id IS NULL THEN owner.collection_icon ELSE collection.icon END AS icon,
    CASE WHEN collection.id IS NULL THEN owner.collection_color ELSE collection.color END AS color,
    COALESCE({$beforeMain}, false) AS before_main,
    array_to_json(array_agg(DISTINCT ci.puzzle_id)) AS puzzle_ids
FROM collection_item ci
JOIN player owner ON owner.id = ci.player_id
LEFT JOIN collection ON collection.id = ci.collection_id
WHERE ci.player_id = :playerId
    AND collection.organization_id IS NULL
GROUP BY collection.id, owner.id
ORDER BY collection.id IS NOT NULL, {$order}
SQL;

        $rows = $this->database
            ->executeQuery($query, ['playerId' => $playerId])
            ->fetchAllAssociative();

        $main = null;
        $collections = [];

        foreach ($rows as $row) {
            /** @var array{
             *     id: null|string,
             *     name: null|string,
             *     type: null|string,
             *     icon: null|string,
             *     color: null|string,
             *     before_main: bool,
             *     puzzle_ids: string,
             * } $row
             */
            /** @var list<string> $puzzleIds */
            $puzzleIds = json_decode($row['puzzle_ids'], true, flags: JSON_THROW_ON_ERROR);
            $puzzleIds = array_map(strtolower(...), $puzzleIds);

            $collection = new CollectionPuzzleIds(
                collectionId: $row['id'],
                name: $row['name'],
                look: CollectionLook::fromStored($row['type'], $row['icon'], $row['color']),
                puzzleIds: $puzzleIds,
                beforeMain: $row['before_main'],
            );

            if ($collection->isMain()) {
                $main = $collection;
            } else {
                $collections[] = $collection;
            }
        }

        $ordered = [];

        foreach (CollectionOrder::withMain($collections) as $collection) {
            $collection ??= $main;

            if ($collection !== null) {
                $ordered[] = $collection;
            }
        }

        return $ordered;
    }
}
