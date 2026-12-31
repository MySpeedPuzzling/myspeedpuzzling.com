<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\MyWaitingTime;

/**
 * The viewer's own times of one puzzle that wait for verification, alone and together (docs/features/puzzle-page.md "My card
 * first"). For the viewer themself only: to everybody else such a time does not exist.
 */
readonly final class GetMyWaitingTimes
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Newest first
     *
     * @return list<MyWaitingTime>
     */
    public function forPuzzle(string $playerId, string $puzzleId): array
    {
        $query = <<<SQL
SELECT
    pst.id AS time_id,
    pst.seconds_to_solve,
    pst.puzzlers_count,
    pst.finished_at,
    pst.finished_at_precision
FROM puzzle_solving_time pst
WHERE pst.puzzle_id = :puzzleId
    AND pst.suspicious = true
    AND pst.seconds_to_solve IS NOT NULL
    AND (
        pst.player_id = :playerId
        OR (pst.team IS NOT NULL AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID))))
    )
ORDER BY COALESCE(pst.finished_at, pst.tracked_at) DESC, pst.tracked_at DESC
SQL;

        /** @var list<array{time_id: string, seconds_to_solve: int, puzzlers_count: int, finished_at: null|string, finished_at_precision: null|string}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'puzzleId' => $puzzleId])
            ->fetchAllAssociative();

        return array_map(MyWaitingTime::fromDatabaseRow(...), $rows);
    }
}
