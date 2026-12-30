<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\JoinedPuzzleOwnThings;

/**
 * The player's own results (not shown yet ones too) and collections of one puzzle, for the words after "Yes, the same" -
 * only ever told to the player themselves.
 */
readonly final class GetJoinedPuzzleOwnThings
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function of(string $puzzleId, string $playerId): JoinedPuzzleOwnThings
    {
        /** @var array{results: int, in_collection: bool} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    (SELECT COUNT(*) FROM puzzle_solving_time WHERE puzzle_id = :puzzleId AND player_id = :playerId)
        + (SELECT COUNT(*) FROM hidden_result WHERE puzzle_id = :puzzleId AND player_id = :playerId AND status = 'waiting') AS results,
    EXISTS (SELECT 1 FROM collection_item WHERE puzzle_id = :puzzleId AND player_id = :playerId) AS in_collection
SQL,
            ['puzzleId' => $puzzleId, 'playerId' => $playerId],
        );

        return new JoinedPuzzleOwnThings($row['results'], $row['in_collection']);
    }
}
