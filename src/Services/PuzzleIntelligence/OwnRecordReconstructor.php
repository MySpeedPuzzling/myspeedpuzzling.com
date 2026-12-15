<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Value\OwnRecordModel;
use SpeedPuzzling\Web\Value\OwnResult;
use SpeedPuzzling\Web\Value\PiecesGroup;

/**
 * v12's prediction of many past solves of one player in one pass (README "Candidate v12") - the backfill's. Every solve
 * reads what was known at its moment (OwnRecord), the same rows the live add read (GetPlayerOwnRecord) and the daily fit
 * reads (OwnRecordRecalculator).
 *
 * The misses come from the base rows (v7's first tries, v11's repeats) as they are stored once the pass is over: the caller
 * hands over the ones it is about to write ($bases), everything else is read from the database. So one pass that makes v11
 * and v12 rows writes the same numbers as two.
 */
readonly final class OwnRecordReconstructor
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Two statements. A time without a base (not predictable, pending, an unboxed solve) is left out of the result.
     *
     * @param list<string> $timeIds
     * @param array<string, null|TimePredictionResult> $bases time id => its base prediction after this pass (null = none)
     * @return array<string, null|TimePredictionResult> null = there is a base, but v12 has nothing for it (a repeat whose
     *                                                  earlier solve is gone)
     */
    public function reconstruct(string $playerId, array $timeIds, array $bases, OwnRecordModel $model): array
    {
        /** @var list<array{id: string, puzzle_id: string, pieces_count: int|string, seconds_to_solve: int|string, counts: bool, unboxed: bool, solved_ts: float|string, tracked_ts: float|string, repeat: null|bool, predicted_seconds: null|int|string, range80_low: null|int|string, range80_high: null|int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative('
            SELECT pst.id, pst.puzzle_id, p.pieces_count, pst.seconds_to_solve, pst.unboxed,
                (' . OwnRecordSql::countsAsResult('pst') . ') AS counts,
                EXTRACT(EPOCH FROM COALESCE(pst.finished_at, pst.tracked_at)) AS solved_ts,
                EXTRACT(EPOCH FROM pst.tracked_at) AS tracked_ts,
                base.model_version <> :firstTryVersion AS repeat,
                base.predicted_seconds, base.range80_low, base.range80_high
            FROM puzzle_solving_time pst
            JOIN puzzle p ON p.id = pst.puzzle_id
            LEFT JOIN solving_time_prediction base ON base.time_id = pst.id AND ((' . OwnRecordSql::isBase('base', false) . ') OR (' . OwnRecordSql::isBase('base', true) . "))
            WHERE pst.player_id = :playerId
                AND pst.puzzling_type = 'solo'
                AND pst.seconds_to_solve IS NOT NULL
            ORDER BY COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at, pst.id
        ", ['playerId' => $playerId, 'firstTryVersion' => CandidatePredictionCalculator::MODEL_VERSION]);

        $targets = array_flip($timeIds);
        $activity = $this->activity($playerId);
        /** @var array<int, list<OwnResult>> $results 0 = first tries, 1 = repeats */
        $results = [0 => [], 1 => []];
        /** @var array<string, array{0: float, 1: float, 2: null|float}> $lastSolves puzzle => the last solve's (solved, tracked), and when the one before it was solved */
        $lastSolves = [];
        $predictions = [];

        foreach ($rows as $row) {
            [$solved, $tracked] = [(float) $row['solved_ts'], (float) $row['tracked_ts']];
            $group = PiecesGroup::fromPiecesCount((int) $row['pieces_count']);
            $last = $lastSolves[$row['puzzle_id']] ?? null;
            // Two solves at the very same moment: neither is the other's earlier one
            $lastSolved = $last === null || [$last[0], $last[1]] < [$solved, $tracked] ? $last[0] ?? null : $last[2];

            if (array_key_exists($row['id'], $bases)) {
                $base = $bases[$row['id']];
                $repeat = $base?->isPersonalized;
                [$predicted, $low80, $high80] = [$base?->predictedSeconds, $base?->range80LowSeconds, $base?->range80HighSeconds];
            } else {
                $base = null;
                $repeat = $row['repeat'];
                [$predicted, $low80, $high80] = array_map(static fn (null|int|string $value): null|int => $value !== null ? (int) $value : null, [$row['predicted_seconds'], $row['range80_low'], $row['range80_high']]);
            }

            if ($base !== null && $row['unboxed'] === false && isset($targets[$row['id']])) {
                $kind = (int) $base->isPersonalized;
                $gapDays = $base->isPersonalized && $lastSolved !== null ? max(0, (int) floor(($solved - $lastSolved) / 86400)) : null;
                $predictions[$row['id']] = $base->isPersonalized && $gapDays === null ? null : $model->part($base->isPersonalized)->apply(
                    $base,
                    OwnRecord::inputs(
                        OwnRecord::known($results[$kind], $solved, $tracked),
                        $group,
                        OwnRecord::knownDays($activity, $solved, $tracked),
                        OwnRecord::dayOf($solved),
                    ),
                    $gapDays,
                );
            }

            if ($row['counts'] && $repeat !== null) {
                $result = OwnResult::of((int) $row['seconds_to_solve'], $predicted, $low80, $high80, $group, $solved, $tracked);

                if ($result !== null) {
                    $results[(int) $repeat][] = $result;
                }
            }

            if ($row['counts']) {
                $lastSolves[$row['puzzle_id']] = [$solved, $tracked, $lastSolved];
            }
        }

        return $predictions;
    }

    /**
     * @return list<float> solved, tracked, solved, tracked … oldest first (OwnRecord::knownDays())
     */
    private function activity(string $playerId): array
    {
        $activity = [];

        /** @var array{solved_ts: float|string, tracked_ts: float|string} $row */
        foreach (
            $this->connection->iterateAssociative('
            SELECT EXTRACT(EPOCH FROM COALESCE(pst.finished_at, pst.tracked_at)) AS solved_ts, EXTRACT(EPOCH FROM pst.tracked_at) AS tracked_ts
            FROM puzzle_solving_time pst
            WHERE ' . OwnRecordSql::tookPart('pst', ':playerId') . '
            ORDER BY COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at, pst.id
        ', ['playerId' => $playerId]) as $row
        ) {
            $activity[] = (float) $row['solved_ts'];
            $activity[] = (float) $row['tracked_ts'];
        }

        return $activity;
    }
}
