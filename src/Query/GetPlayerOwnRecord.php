<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecord;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecordSql;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelParametersProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Value\OwnResult;
use SpeedPuzzling\Web\Value\PiecesGroup;
use SpeedPuzzling\Web\Value\PlayerOwnRecord;
use SpeedPuzzling\Web\Value\SolveMoment;

/**
 * v12's inputs of one player (README "Candidate v12") and its fit - one statement, whatever the number of puzzles on the
 * page: their last OwnRecord::RESULTS results with a stored base prediction per kind (OwnRecordSql) and the days of their
 * last OwnRecord::ACTIVITY results of any kind. Null = v12 has no fit.
 *
 * With $before only what was known at that moment (OwnRecord's rule: strictly before in (solved, tracked), recorded no
 * later) - an added time's, or a past solve's computed now; without it everything there is.
 */
readonly final class GetPlayerOwnRecord
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * v12's prediction of one solve on its base (v7's first try, v11's repeat) - an added one, or a stored one whose shown
     * prediction is computed now: what was known at its moment, the solve itself left out. Null = no fit, or a repeat
     * without an earlier solve.
     */
    public function ofSolve(string $playerId, string $puzzleId, int $piecesCount, TimePredictionResult $base, SolveMoment $moment, string $timeId): null|TimePredictionResult
    {
        [$ownRecord, $lastSolvedAt] = $this->read($playerId, $timeId, $moment, $base->isPersonalized ? $puzzleId : null);

        return $ownRecord?->apply($base, $piecesCount, $base->isPersonalized && $lastSolvedAt !== null ? TimePredictionCalculator::gapDays($moment->solvedAt, $lastSolvedAt) : null);
    }

    public function ofPlayer(string $playerId, null|string $excludeTimeId = null, null|SolveMoment $before = null): null|PlayerOwnRecord
    {
        return $this->read($playerId, $excludeTimeId, $before, null)[0];
    }

    /**
     * @param null|string $puzzleId also the moment of the player's last solve of the puzzle (the personal prediction's rule)
     * @return array{0: null|PlayerOwnRecord, 1: null|DateTimeImmutable}
     */
    private function read(string $playerId, null|string $excludeTimeId, null|SolveMoment $before, null|string $puzzleId): array
    {
        $params = ['playerId' => $playerId, ...PredictionModelParametersProvider::OWN_RECORD_PARAMS];

        if ($excludeTimeId !== null) {
            $params['excludeTimeId'] = $excludeTimeId;
        }

        if ($before !== null) {
            $params['solvedAt'] = $before->solvedAt->format('Y-m-d H:i:s');
            $params['trackedAt'] = $before->trackedAt->format('Y-m-d H:i:s');
        }

        if ($puzzleId !== null) {
            $params['puzzleId'] = $puzzleId;
        }

        /** @var array{model: null|string, first_tries: null|string, repeats: null|string, days: null|string, last_solved?: null|string}|false $row */
        $row = $this->database->fetchAssociative(self::statement($excludeTimeId !== null, $before !== null, $puzzleId !== null), $params);
        $model = PredictionModelParametersProvider::ownRecordFromJson($row !== false ? $row['model'] : null);

        if ($row === false || $model === null) {
            return [null, null];
        }

        $moment = ($before->solvedAt ?? $this->clock->now())->format('Y-m-d');

        return [new PlayerOwnRecord(
            $model,
            self::results($row['first_tries']),
            self::results($row['repeats']),
            self::days($row['days']),
            OwnRecord::dayOf((float) (new DateTimeImmutable($moment, new DateTimeZone('UTC')))->getTimestamp()),
        ), isset($row['last_solved']) ? new DateTimeImmutable($row['last_solved']) : null];
    }

    /**
     * The statement (expects :playerId and PredictionModelParametersProvider::OWN_RECORD_PARAMS; with $exclude
     * :excludeTimeId, with $before :solvedAt and :trackedAt, with $lastSolve :puzzleId) - public for EXPLAIN on a production copy.
     */
    public static function statement(bool $exclude, bool $before, bool $lastSolve = false): string
    {
        $known = ($exclude ? ' AND pst.id <> :excludeTimeId' : '')
            . ($before ? ' AND (COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at) < (CAST(:solvedAt AS timestamp), CAST(:trackedAt AS timestamp)) AND pst.tracked_at <= CAST(:trackedAt AS timestamp)' : '');
        $newestFirst = 'COALESCE(pst.finished_at, pst.tracked_at) DESC, pst.tracked_at DESC, pst.id DESC';
        $results = static fn (bool $repeat): string => "
            SELECT json_agg(json_build_array(own.seconds_to_solve, own.predicted_seconds, own.range80_low, own.range80_high, own.pieces_count) ORDER BY own.place)
            FROM (
                SELECT pst.seconds_to_solve, base.predicted_seconds, base.range80_low, base.range80_high, p.pieces_count,
                    row_number() OVER (ORDER BY {$newestFirst}) AS place
                FROM puzzle_solving_time pst
                JOIN solving_time_prediction base ON base.time_id = pst.id AND " . OwnRecordSql::isBase('base', $repeat) . '
                JOIN puzzle p ON p.id = pst.puzzle_id
                WHERE pst.player_id = :playerId
                    AND ' . OwnRecordSql::countsAsResult('pst') . "
                    AND base.predicted_seconds > 0 AND base.range80_low > 0 AND base.range80_high > base.range80_low
                    {$known}
                ORDER BY {$newestFirst}
                LIMIT " . OwnRecord::RESULTS . '
            ) own';

        $lastSolved = $lastSolve ? ", (
                SELECT max(COALESCE(pst.finished_at, pst.tracked_at))
                FROM puzzle_solving_time pst
                WHERE pst.player_id = :playerId
                    AND pst.puzzle_id = :puzzleId
                    AND pst.puzzling_type = 'solo'
                    AND pst.suspicious = false
                    AND pst.seconds_to_solve IS NOT NULL
                    AND pst.unboxed = false"
                    . ($exclude ? ' AND pst.id <> :excludeTimeId' : '')
                    . ($before ? ' AND (COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at) < (CAST(:solvedAt AS timestamp), CAST(:trackedAt AS timestamp))' : '') . '
            ) AS last_solved' : '';

        // Nothing but the fit's row is read while there is no fit
        return 'SELECT fit.parameters AS model, (' . $results(false) . ') AS first_tries, (' . $results(true) . ") AS repeats, (
                SELECT json_agg(json_build_array(active.day, active.recorded) ORDER BY active.place)
                FROM (
                    SELECT COALESCE(pst.finished_at, pst.tracked_at)::date - DATE '1970-01-01' AS day,
                        pst.tracked_at::date - DATE '1970-01-01' AS recorded,
                        row_number() OVER (ORDER BY {$newestFirst}) AS place
                    FROM puzzle_solving_time pst
                    WHERE " . OwnRecordSql::tookPart('pst', ':playerId') . "
                        {$known}
                    ORDER BY {$newestFirst}
                    LIMIT " . OwnRecord::ACTIVITY . '
                ) active
            ) AS days' . $lastSolved . '
            FROM (' . PredictionModelParametersProvider::OWN_RECORD_SQL . ') fit';
    }

    /**
     * @return list<OwnResult>
     */
    private static function results(null|string $json): array
    {
        $results = [];

        foreach (self::decoded($json) as $row) {
            if (!is_array($row) || count($row) !== 5) {
                continue;
            }

            [$seconds, $predicted, $low80, $high80, $pieces] = array_map(static fn (mixed $value): int => is_numeric($value) ? (int) $value : 0, array_values($row));
            // The statement has already kept only the known ones, newest first
            $result = OwnResult::of($seconds, $predicted, $low80, $high80, PiecesGroup::fromPiecesCount($pieces), 0.0, 0.0);

            if ($result !== null) {
                $results[] = $result;
            }
        }

        return $results;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private static function days(null|string $json): array
    {
        $days = [];

        foreach (self::decoded($json) as $day) {
            if (is_array($day) && is_numeric($day[0] ?? null) && is_numeric($day[1] ?? null)) {
                $days[] = [(int) $day[0], (int) $day[1]];
            }
        }

        return $days;
    }

    /**
     * @return list<mixed>
     */
    private static function decoded(null|string $json): array
    {
        $data = $json !== null ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : null;

        return is_array($data) ? array_values($data) : [];
    }
}
