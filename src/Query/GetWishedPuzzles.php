<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\WishedPuzzleOverview;
use SpeedPuzzling\Web\Value\WishedPuzzle;

/**
 * Which of these puzzles the player wishes for - on the built-in wishlist or in a Wishlist collection, one rule
 * (WishedPuzzle, docs/features/collections/types-and-look.md "The Wishlist type"). For the player themselves only.
 */
readonly final class GetWishedPuzzles
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     *
     * @return array<string, WishedPuzzleOverview> by puzzle id - the others are left out
     */
    public function among(string $playerId, array $puzzleIds): array
    {
        $puzzleIds = array_values(array_unique(array_filter(array_map(strtolower(...), $puzzleIds), static fn (string $id): bool => Uuid::isValid($id))));

        if ($puzzleIds === []) {
            return [];
        }

        $wished = WishedPuzzle::condition(':playerId', 'p.id');

        $query = <<<SQL
SELECT p.id, p.name, p.pieces_count
FROM puzzle p
WHERE p.id = ANY(:puzzleIds)
    AND {$wished}
SQL;

        /** @var list<array{id: string, name: string, pieces_count: int}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'puzzleIds' => '{' . implode(',', $puzzleIds) . '}'])
            ->fetchAllAssociative();

        $wishes = [];

        foreach ($rows as $row) {
            $wishes[$row['id']] = new WishedPuzzleOverview($row['id'], $row['name'], $row['pieces_count']);
        }

        return $wishes;
    }
}
