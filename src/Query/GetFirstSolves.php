<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Which of a few puzzles the player solved, alone or with others, and their first time there.
 */
readonly final class GetFirstSolves
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     * @return array<string, null|int> Seconds by the id of a solved puzzle, null = solved without a time that counts
     */
    public function ofPlayer(string $playerId, array $puzzleIds): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        $countsAsSolve = CountsAsSolve::condition('pst');

        /** @var array<string, null|int> */
        return $this->database->fetchAllKeyValue(<<<SQL
SELECT pst.puzzle_id, (array_agg(pst.seconds_to_solve ORDER BY COALESCE(pst.finished_at, pst.tracked_at), pst.id)
    FILTER (WHERE pst.seconds_to_solve IS NOT NULL AND pst.suspicious = false))[1]
FROM puzzle_solving_time pst
WHERE pst.puzzle_id IN (:puzzleIds)
    AND (pst.player_id = :playerId OR (pst.team IS NOT NULL AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))))
    AND {$countsAsSolve}
GROUP BY pst.puzzle_id
SQL, ['puzzleIds' => $puzzleIds, 'playerId' => $playerId], ['puzzleIds' => ArrayParameterType::STRING]);
    }
}
