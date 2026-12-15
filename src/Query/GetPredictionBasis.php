<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecordSql;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\DifficultySource;
use SpeedPuzzling\Web\Value\PaceSource;
use SpeedPuzzling\Web\Value\PredictionBasis;
use SpeedPuzzling\Web\Value\ShownPredictionModel;

/**
 * What the shown prediction of a time rested on - for the recap's prediction card ("Why?", the basis line;
 * docs/features/insights/README.md §3 "Prediction windows"): the shown model's side-by-side row of the time
 * (solving_time_prediction - predictor `candidate` for a candidate's prediction (v7, a v8 repeat), `statistical`
 * otherwise, the time's own model version) and the date of the earlier solve whose time a repeat prediction started from. Read only - what is stored
 * stays as it is.
 */
readonly final class GetPredictionBasis
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function ofTime(string $timeId): null|PredictionBasis
    {
        $candidateShown = ShownPredictionModel::candidateShownSql('pst');
        /** @var false|array{prediction_model_version: null|int|string, difficulty_source: null|string, k_indices: null|int|string, pace_source: null|string, difficulty_used: null|float|string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
            SELECT pst.prediction_model_version, stp.difficulty_source, stp.k_indices, stp.pace_source, stp.difficulty_used
            FROM puzzle_solving_time pst
            LEFT JOIN solving_time_prediction stp
                ON stp.time_id = pst.id
                AND stp.model_version = pst.prediction_model_version
                AND stp.predictor = CASE WHEN {$candidateShown} THEN :candidate ELSE :statistical END
            WHERE pst.id = :timeId
            SQL,
            [
                'timeId' => $timeId,
                'candidate' => ShownPredictionModel::V7->predictor()->value,
                'statistical' => ShownPredictionModel::V3->predictor()->value,
            ],
        );

        if ($row === false) {
            return null;
        }

        return new PredictionBasis(
            modelVersion: $row['prediction_model_version'] !== null ? (int) $row['prediction_model_version'] : null,
            difficultySource: $row['difficulty_source'] !== null ? DifficultySource::tryFrom($row['difficulty_source']) : null,
            kIndices: $row['k_indices'] !== null ? (int) $row['k_indices'] : null,
            paceSource: $row['pace_source'] !== null ? PaceSource::tryFrom($row['pace_source']) : null,
            difficulty: $row['difficulty_used'] !== null ? (float) $row['difficulty_used'] : null,
        );
    }

    /**
     * When the player's latest solo solve of the puzzle before this time was solved, if it took $seconds - the solve a
     * repeat prediction's "last time" is (null when it is not found or its time changed since, e.g. after an edit). The
     * same solves GetPlayerPrediction reads as earlier attempts (solo, timed, not suspicious, not unboxed) - and whether its
     * day is known (an import known to the month is not; one known to the year has no date)
     *
     * @return array{date: null|DateTimeImmutable, day_known: bool}
     */
    public function lastSolve(string $playerId, string $puzzleId, string $timeId, int $seconds): array
    {
        $countsAsSolve = CountsAsSolve::condition('earlier');

        /** @var false|array{seconds_to_solve: int|string, solved_at: string, finished_at_precision: null|string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
            SELECT earlier.seconds_to_solve, COALESCE(earlier.finished_at, earlier.tracked_at) AS solved_at, earlier.finished_at_precision
            FROM puzzle_solving_time earlier
            JOIN puzzle_solving_time this_time ON this_time.id = :timeId
            WHERE earlier.player_id = :playerId
                AND earlier.puzzle_id = :puzzleId
                AND earlier.id != this_time.id
                AND earlier.puzzling_type = 'solo'
                AND earlier.seconds_to_solve IS NOT NULL
                AND {$countsAsSolve}
                AND earlier.suspicious = false
                AND earlier.unboxed = false
                AND (COALESCE(earlier.finished_at, earlier.tracked_at), earlier.tracked_at)
                    < (COALESCE(this_time.finished_at, this_time.tracked_at), this_time.tracked_at)
            ORDER BY COALESCE(earlier.finished_at, earlier.tracked_at) DESC, earlier.tracked_at DESC
            LIMIT 1
            SQL,
            ['timeId' => $timeId, 'playerId' => $playerId, 'puzzleId' => $puzzleId],
        );

        // The fact names the month ("Mar 2025"): a result known only to its year (finished_at on 1 January,
        // docs/features/data-import/date-precision.md) gets no date rather than a wrong month.
        if ($row === false || (int) $row['seconds_to_solve'] !== $seconds || $row['finished_at_precision'] === DatePrecision::Year->value) {
            return ['date' => null, 'day_known' => false];
        }

        return [
            'date' => new DateTimeImmutable($row['solved_at']),
            'day_known' => $row['finished_at_precision'] === null || $row['finished_at_precision'] === DatePrecision::Day->value,
        ];
    }

    /**
     * The player's best solo time on the puzzle as of now, unboxed included - what "your best" means on the puzzle page too
     * (GetPersonalEstimates). Null = none
     */
    public function bestTime(string $playerId, string $puzzleId): null|int
    {
        $countsAsSolve = CountsAsSolve::condition('pst');

        $best = $this->database->fetchOne(
            <<<SQL
            SELECT min(pst.seconds_to_solve)
            FROM puzzle_solving_time pst
            WHERE pst.player_id = :playerId
                AND pst.puzzle_id = :puzzleId
                AND pst.puzzling_type = 'solo'
                AND pst.seconds_to_solve IS NOT NULL
                AND {$countsAsSolve}
                AND pst.suspicious = false
            SQL,
            ['playerId' => $playerId, 'puzzleId' => $puzzleId],
        );

        return is_numeric($best) ? (int) $best : null;
    }

    /**
     * How many days before this time the player last gave any sign here: solved or recorded any result - solo, in a pair or a
     * team, timed or not - among the ones recorded by then. A result recorded lately ends the break however long ago it
     * was solved; one known only to its month or year counts until the end of it: a break is never overstated. Null = nothing
     * before. Never longer than the break v12 counted (OwnRecord).
     */
    public function awayDays(string $playerId, string $timeId): null|int
    {
        $tookPart = OwnRecordSql::tookPart('earlier', ':playerId');

        /** @var false|null|int|string $days */
        $days = $this->database->fetchOne(
            <<<SQL
            SELECT MAX(COALESCE(this_time.finished_at, this_time.tracked_at))::date - MAX(GREATEST(earlier.tracked_at::date, CASE earlier.finished_at_precision
                WHEN 'month' THEN (DATE_TRUNC('month', earlier.finished_at) + INTERVAL '1 month - 1 day')::date
                WHEN 'year' THEN (DATE_TRUNC('year', earlier.finished_at) + INTERVAL '1 year - 1 day')::date
                ELSE COALESCE(earlier.finished_at, earlier.tracked_at)::date
            END))
            FROM puzzle_solving_time this_time
            JOIN puzzle_solving_time earlier ON {$tookPart}
            WHERE this_time.id = :timeId
                AND earlier.id <> this_time.id
                AND earlier.tracked_at <= this_time.tracked_at
            SQL,
            ['timeId' => $timeId, 'playerId' => $playerId],
        );

        return is_numeric($days) ? max(0, (int) $days) : null;
    }

    /**
     * How much wider v12's 80 % range of the time is than the one it was built on (v11's of a repeat, v7's of a first try),
     * both as stored: 1.1 = 10 % wider. Null = one of the rows is not there.
     */
    public function rangeWidening(string $timeId): null|float
    {
        $isBase = '((' . OwnRecordSql::isBase('base', false) . ') OR (' . OwnRecordSql::isBase('base', true) . '))';

        /** @var false|null|float|string $widening */
        $widening = $this->database->fetchOne(
            <<<SQL
            SELECT LN(own.range80_high::float / own.range80_low) / LN(base.range80_high::float / base.range80_low)
            FROM solving_time_prediction own
            JOIN solving_time_prediction base ON base.time_id = own.time_id AND {$isBase}
            WHERE own.time_id = :timeId
                AND own.predictor = :candidate
                AND own.model_version = :ownRecord
                AND own.range80_low > 0
                AND base.range80_low > 0
                AND base.range80_high > base.range80_low
            SQL,
            ['timeId' => $timeId, 'candidate' => ShownPredictionModel::V7->predictor()->value, 'ownRecord' => ShownPredictionModel::OWN_RECORD_VERSION],
        );

        return is_numeric($widening) ? (float) $widening : null;
    }
}
