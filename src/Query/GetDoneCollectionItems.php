<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\DoneCollectionItem;
use SpeedPuzzling\Web\Value\OpenCollectionItem;

/**
 * The "Done" section of a To do or Ordered list (docs/features/collections/types-and-look.md "Done (To do, Ordered, Wishlist)"):
 * the items GetCollectionItems leaves out. It tells what the owner solved or got - **only ever called with the signed-in
 * player's own id**, never for a visitor, an API answer or a count somebody else sees (DoneItemsPrivacyCanaryTest).
 */
readonly final class GetDoneCollectionItems
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<DoneCollectionItem> the last finished first
     */
    public function ofSignedInOwner(string $collectionId, string $signedInPlayerId): array
    {
        $open = OpenCollectionItem::condition('ci');

        $query = <<<SQL
SELECT
    ci.id AS collection_item_id,
    ci.done_at,
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name AS manufacturer_name
FROM collection_item ci
JOIN puzzle p ON p.id = ci.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
WHERE ci.player_id = :playerId AND ci.collection_id = :collectionId AND NOT {$open}
ORDER BY ci.done_at DESC, ci.id DESC
SQL;

        /** @var list<array{collection_item_id: string, done_at: string, puzzle_id: string, puzzle_name: string, pieces_count: int, image: null|string, image_ratio: null|string|float, manufacturer_name: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'playerId' => $signedInPlayerId,
            'collectionId' => $collectionId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        return array_map(static fn (array $row): DoneCollectionItem => new DoneCollectionItem(
            collectionItemId: $row['collection_item_id'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            manufacturerName: $row['manufacturer_name'],
            piecesCount: $row['pieces_count'],
            image: $row['image'],
            imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
            doneAt: new DateTimeImmutable($row['done_at']),
        ), $rows);
    }
}
