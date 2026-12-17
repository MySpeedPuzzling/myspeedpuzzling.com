<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\SolveOfPuzzle;
use SpeedPuzzling\Web\Value\DatePrecision;

/**
 * When the player solved these puzzles - every solve of theirs, with a time or without, alone or in a pair or team; an
 * unfinished result is none (CountsAsSolve). For the player's own To do lists (Services\ToDoItems), never shown: a
 * result whose time waits for verification is a solved puzzle all the same.
 */
readonly final class GetSolvesOfPuzzles
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     * @return array<string, non-empty-list<SolveOfPuzzle>> keyed by puzzle id, the oldest solve first
     */
    public function ofPlayer(string $playerId, array $puzzleIds): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        $countsAsSolve = CountsAsSolve::condition('pst');

        // Team membership as a jsonb containment test - custom_pst_team_puzzlers_gin, as in GetUserPuzzleStatuses
        $query = <<<SQL
SELECT pst.id, pst.puzzle_id, pst.finished_at, pst.finished_at_precision, pst.tracked_at
FROM puzzle_solving_time pst
WHERE pst.puzzle_id IN (:puzzleIds)
    AND (pst.player_id = :playerId OR (pst.team IS NOT NULL AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))))
    AND {$countsAsSolve}
ORDER BY COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at, pst.id
SQL;

        /** @var list<array{id: string, puzzle_id: string, finished_at: null|string, finished_at_precision: null|string, tracked_at: string}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'puzzleIds' => $puzzleIds], ['puzzleIds' => ArrayParameterType::STRING])
            ->fetchAllAssociative();

        $solves = [];

        foreach ($rows as $row) {
            $solves[$row['puzzle_id']][] = new SolveOfPuzzle(
                resultId: $row['id'],
                puzzleId: $row['puzzle_id'],
                finishedAt: $row['finished_at'] !== null ? new DateTimeImmutable($row['finished_at']) : null,
                precision: DatePrecision::ofStored($row['finished_at_precision']),
                trackedAt: new DateTimeImmutable($row['tracked_at']),
            );
        }

        return $solves;
    }
}
