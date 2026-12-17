<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\OwnCopy;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;

/**
 * Which of the given puzzles the player owns ("You own this" in the site search - docs/features/collections/
 * home-collection/README.md "Owner tools"). One statement on the puzzles found only (≤ 60 ids; the index on
 * puzzle_id, then the player). The player's own data - called for the signed-in player.
 */
readonly final class GetOwnCopiesOfPuzzles
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     * @return array<string, OwnCopy> keyed by puzzle id
     */
    public function ofPlayer(string $playerId, array $puzzleIds): array
    {
        $puzzleIds = array_values(array_filter($puzzleIds, Uuid::isValid(...)));

        if ($puzzleIds === [] || Uuid::isValid($playerId) === false) {
            return [];
        }

        $owned = OwnedCollectionItem::condition('ci');

        $query = <<<SQL
SELECT DISTINCT ON (ci.puzzle_id)
    ci.puzzle_id,
    ci.id,
    MAX(ci.copies) OVER (PARTITION BY ci.puzzle_id) AS copies
FROM collection_item ci
WHERE ci.player_id = :playerId
    AND {$owned}
    AND ci.puzzle_id IN (:puzzleIds)
ORDER BY ci.puzzle_id, (ci.collection_id IS NULL) DESC, ci.added_at, ci.id
SQL;

        /** @var list<array{puzzle_id: string, id: string, copies: int|string}> $rows */
        $rows = $this->database->executeQuery(
            $query,
            ['playerId' => $playerId, 'puzzleIds' => $puzzleIds],
            ['puzzleIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        $copies = [];

        foreach ($rows as $row) {
            $copies[$row['puzzle_id']] = new OwnCopy($row['id'], (int) $row['copies']);
        }

        return $copies;
    }
}
