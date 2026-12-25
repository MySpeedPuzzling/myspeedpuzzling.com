<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\PuzzleCollectionOverview;
use SpeedPuzzling\Web\Value\BareCollectionItem;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\OpenCollectionItem;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;

readonly final class GetPuzzleCollections
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The open item on one list of the player, null = the main collection.
     */
    public function onList(string $playerId, string $puzzleId, null|string $collectionId): null|PuzzleCollectionOverview
    {
        return array_find(
            $this->byPlayerAndPuzzle($playerId, $puzzleId),
            static fn (PuzzleCollectionOverview $item): bool => $item->collectionId === $collectionId,
        );
    }

    /**
     * The open items of the puzzle, on every list of the player.
     *
     * @return list<PuzzleCollectionOverview>
     */
    public function byPlayerAndPuzzle(string $playerId, string $puzzleId): array
    {
        // Finished on a list = no longer on it (OpenCollectionItem)
        $open = OpenCollectionItem::joinedCondition('ci', 'c');

        $owned = OwnedCollectionItem::joinedCondition('c');
        $bare = BareCollectionItem::condition('ci');

        $query = <<<SQL
SELECT
    ci.id as collection_item_id,
    c.id as collection_id,
    c.name as collection_name,
    c.visibility,
    ci.added_at,
    ci.open_since,
    {$owned} AS is_owned,
    {$bare} AS is_bare
FROM collection_item ci
LEFT JOIN collection c ON ci.collection_id = c.id
WHERE ci.player_id = :playerId AND ci.puzzle_id = :puzzleId AND {$open}
ORDER BY
    CASE WHEN ci.collection_id IS NULL THEN 0 ELSE 1 END,
    c.name ASC
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                'puzzleId' => $puzzleId,
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): PuzzleCollectionOverview {
            /** @var array{
             *     collection_item_id: string,
             *     collection_id: string|null,
             *     collection_name: string|null,
             *     visibility: string|null,
             *     added_at: string,
             *     open_since: string|null,
             *     is_owned: bool,
             *     is_bare: bool,
             * } $row
             */

            return new PuzzleCollectionOverview(
                collectionItemId: $row['collection_item_id'],
                collectionId: $row['collection_id'],
                collectionName: $row['collection_name'] ?? 'Puzzle Collection',
                visibility: $row['visibility'] !== null ? CollectionVisibility::from($row['visibility']) : CollectionVisibility::Private,
                addedAt: new DateTimeImmutable($row['added_at']),
                isOwned: $row['is_owned'],
                isBare: $row['is_bare'],
                openSince: $row['open_since'] === null ? null : new DateTimeImmutable($row['open_since']),
            );
        }, $data);
    }
}
