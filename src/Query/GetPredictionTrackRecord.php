<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\PredictionTrackRecord;
use SpeedPuzzling\Web\Value\PredictionWindow;
use SpeedPuzzling\Web\Value\PredictionZones;

/**
 * The player's last times next to what we predicted for them, as of one solve of theirs - for the dots inside the recap
 * card's "Why?" (docs/features/insights/prediction-feel.md, decision 14). Only for the player themselves and an admin: it
 * is the player's own history.
 *
 * Solo, boxed, timed, not suspicious, with a range stored live; up to the solve in (solved, tracked) order, so a
 * recap opened later shows the record of then. A solve without a live prediction (added later) has no record. One
 * statement by the player's index.
 */
readonly final class GetPredictionTrackRecord
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function asOfTime(string $timeId): null|PredictionTrackRecord
    {
        /** @var list<array{id: string, seconds: int|string, predicted: int|string, low: int|string, high: int|string, low80: null|int|string, high80: null|int|string}> $rows */
        $rows = $this->database->executeQuery(
            <<<'SQL'
            WITH me AS MATERIALIZED (
                SELECT t.player_id, t.tracked_at, COALESCE(t.finished_at, t.tracked_at) AS solved_at
                FROM puzzle_solving_time t
                WHERE t.id = :timeId AND t.player_id IS NOT NULL
            )
            SELECT pst.id, pst.seconds_to_solve AS seconds, pst.predicted_seconds AS predicted,
                pst.predicted_range_low_seconds AS low, pst.predicted_range_high_seconds AS high,
                pst.predicted_range80_low_seconds AS low80, pst.predicted_range80_high_seconds AS high80
            FROM me
            JOIN puzzle_solving_time pst ON pst.player_id = me.player_id
            WHERE pst.puzzling_type = 'solo'
                AND pst.prediction_source = 'live'
                AND pst.predicted_seconds > 0
                AND pst.predicted_range_low_seconds IS NOT NULL
                AND pst.predicted_range_high_seconds IS NOT NULL
                AND pst.seconds_to_solve > 0
                AND pst.suspicious = false
                AND pst.unboxed = false
                AND (COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at) <= (me.solved_at, me.tracked_at)
            ORDER BY (pst.id = :timeId) DESC, COALESCE(pst.finished_at, pst.tracked_at) DESC, pst.tracked_at DESC, pst.id DESC
            LIMIT :last
            SQL,
            ['timeId' => $timeId, 'last' => PredictionTrackRecord::LAST],
        )->fetchAllAssociative();

        if ($rows === [] || $rows[0]['id'] !== $timeId) {
            return null;
        }

        return PredictionTrackRecord::of(array_map(static function (array $row): array {
            $predicted = (int) $row['predicted'];

            return [
                'seconds' => (int) $row['seconds'],
                'zones' => PredictionZones::of(
                    PredictionWindow::rounded((int) $row['low'], (int) $row['high'], $predicted),
                    $row['low80'] !== null && $row['high80'] !== null
                        ? PredictionWindow::rounded((int) $row['low80'], (int) $row['high80'], $predicted)
                        : null,
                ),
            ];
        }, $rows));
    }
}
