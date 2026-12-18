<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\PuzzleOnSharedCollection;
use SpeedPuzzling\Web\Value\OpenCollectionItem;

/**
 * What the page "Add puzzles" of a collection shared with the viewer needs to know about the list
 * (docs/features/collections/types-and-look.md "Adding together"). The caller asks CollectionAccess::canAdd() first. The
 * owner's finished puzzles are not on the list, like for everybody else (OpenCollectionItem).
 */
readonly final class GetPuzzlesOnSharedCollection
{
    public const int OWN_LIMIT = 100;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The ones the viewer added, newest first.
     *
     * @return list<PuzzleOnSharedCollection>
     */
    public function addedBy(string $viewerId, string $collectionId): array
    {
        return array_values($this->puzzles(
            'ci.added_by_id = :viewerId ORDER BY COALESCE(ci.open_since, ci.added_at) DESC, ci.id LIMIT ' . self::OWN_LIMIT,
            $viewerId,
            $collectionId,
            [],
        ));
    }

    /**
     * Those of the given puzzles that are on the list.
     *
     * @param list<string> $puzzleIds
     * @return array<string, PuzzleOnSharedCollection> keyed by puzzle id
     */
    public function among(array $puzzleIds, string $viewerId, string $collectionId): array
    {
        return $puzzleIds === [] ? [] : $this->puzzles('ci.puzzle_id IN (:puzzleIds)', $viewerId, $collectionId, $puzzleIds);
    }

    public function countAddedBy(string $viewerId, string $collectionId): int
    {
        $open = OpenCollectionItem::condition('ci');
        $count = $this->database->fetchOne(
            "SELECT COUNT(*) FROM collection_item ci WHERE ci.collection_id = :collectionId AND ci.added_by_id = :viewerId AND {$open}",
            ['collectionId' => $collectionId, 'viewerId' => $viewerId],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @param list<string> $puzzleIds
     * @return array<string, PuzzleOnSharedCollection>
     */
    private function puzzles(string $condition, string $viewerId, string $collectionId, array $puzzleIds): array
    {
        $open = OpenCollectionItem::condition('ci');

        /** @var list<array{puzzle_id: string, puzzle_name: string, pieces_count: int, manufacturer_name: null|string, image: null|string, image_ratio: null|string, added_by_viewer: bool}> $rows */
        $rows = $this->database
            ->executeQuery(
                <<<SQL
SELECT
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    p.pieces_count,
    m.name AS manufacturer_name,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    COALESCE(ci.added_by_id = :viewerId, false) AS added_by_viewer
FROM collection_item ci
JOIN puzzle p ON p.id = ci.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
WHERE ci.collection_id = :collectionId AND {$open} AND {$condition}
SQL,
                [
                    'collectionId' => $collectionId,
                    'viewerId' => $viewerId,
                    'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                    ...($puzzleIds === [] ? [] : ['puzzleIds' => $puzzleIds]),
                ],
                $puzzleIds === [] ? [] : ['puzzleIds' => ArrayParameterType::STRING],
            )
            ->fetchAllAssociative();

        $puzzles = [];

        foreach ($rows as $row) {
            $puzzles[$row['puzzle_id']] = new PuzzleOnSharedCollection(
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                piecesCount: $row['pieces_count'],
                manufacturerName: $row['manufacturer_name'],
                image: $row['image'],
                imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
                addedByViewer: $row['added_by_viewer'],
            );
        }

        return $puzzles;
    }
}
