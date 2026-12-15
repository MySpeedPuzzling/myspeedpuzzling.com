<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Value\UsualChangeModel;

/**
 * v13's prediction of many past repeats of one player in one pass (README "Candidate v13") - the backfill's. Every solve
 * reads what was known at its moment (UsualChangeHistory), the same walk as the live add (GetPlayerUsualChange) and the daily
 * fit (UsualChangeRecalculator).
 *
 * v12's and v7's predictions are the ones stored once the pass is over: the caller hands over those of the times it is
 * working on ($bases), the others are read from the database - so one pass that makes v12 and v13 rows writes the same
 * numbers as two.
 */
readonly final class UsualChangeReconstructor
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * One statement. A time that is no repeat of v12 and v7 after this pass is left out of the result.
     *
     * @param array<string, array{0: null|TimePredictionResult, 1: null|int}> $bases the times to predict => v12's repeat, v7's
     *                                                                             repeat in seconds (null = none)
     * @return array<string, null|TimePredictionResult> null = v12 has a repeat, but no earlier solve was known then
     */
    public function reconstruct(string $playerId, array $bases, UsualChangeModel $model): array
    {
        /** @var list<array{id: string, puzzle_id: string, seconds_to_solve: int|string, counts: bool, unboxed: bool, solved_ts: float|string, tracked_ts: float|string, v12: null|int|string, v7: null|int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative('
            SELECT pst.id, pst.puzzle_id, pst.seconds_to_solve, pst.unboxed,
                (' . OwnRecordSql::countsAsResult('pst') . ') AS counts,
                EXTRACT(EPOCH FROM COALESCE(pst.finished_at, pst.tracked_at)) AS solved_ts,
                EXTRACT(EPOCH FROM pst.tracked_at) AS tracked_ts,
                own_row.predicted_seconds AS v12, first_row.predicted_seconds AS v7
            FROM puzzle_solving_time pst
            ' . UsualChangeSql::predictionJoins('pst') . "
            WHERE pst.player_id = :playerId
                AND pst.puzzling_type = 'solo'
                AND pst.seconds_to_solve IS NOT NULL
            ORDER BY COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at, pst.id
        ", ['playerId' => $playerId]);

        $history = new UsualChangeHistory();
        $predictions = [];

        foreach ($rows as $row) {
            [$solved, $tracked] = [(float) $row['solved_ts'], (float) $row['tracked_ts']];
            $v12 = $row['v12'] !== null ? (int) $row['v12'] : null;
            $v7 = $row['v7'] !== null ? (int) $row['v7'] : null;

            if (array_key_exists($row['id'], $bases)) {
                [$base, $v7] = $bases[$row['id']];
                $v12 = $base?->predictedSeconds;

                if ($base !== null && $v7 !== null && $row['unboxed'] === false) {
                    $last = $history->last($row['puzzle_id'], $solved, $tracked);
                    $predictions[$row['id']] = $last !== null ? $model->apply($base, $v7, $last, $history->known($last, $solved, $tracked)) : null;
                }
            }

            if ($row['counts']) {
                $history->add($row['puzzle_id'], (int) $row['seconds_to_solve'], $solved, $tracked, $v12, $v7);
            }
        }

        return $predictions;
    }
}
