<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use RuntimeException;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecordSql;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelParametersProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChange;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChangeHistory;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChangeSql;
use SpeedPuzzling\Web\Value\PlayerUsualChange;
use SpeedPuzzling\Web\Value\SolveMoment;

/**
 * v13's inputs of one player (README "Candidate v13") and its fit - one statement, whatever the number of puzzles on the
 * page: their solves with v12's and v7's stored prediction of them as repeats (UsualChangeSql). Null = v13 has no fit.
 *
 * With $before only what was known at that moment (UsualChangeHistory's rule) - an added time's, or a past solve's computed
 * now; without it everything there is, also a solve dated later than now. A stored fit that cannot be read is none for a page (v12
 * is shown) and a failure for ofSolve().
 */
readonly final class GetPlayerUsualChange
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * v13's prediction of one repeat on v12's - an added one, or a stored one whose shown prediction is computed now: what
     * was known at its moment, the solve itself left out. Null = no fit, or no earlier solve known then.
     *
     * @throws RuntimeException the fit is stored but cannot be read: a failure, never "v13 has nothing for this time"
     */
    public function ofSolve(string $playerId, string $puzzleId, TimePredictionResult $v12, int $v7Seconds, SolveMoment $moment, string $timeId): null|TimePredictionResult
    {
        return $this->read($playerId, $timeId, $moment, $puzzleId, mustBeReadable: true)?->apply($puzzleId, $v12, $v7Seconds);
    }

    /**
     * @param null|string $puzzleId the only puzzle that will be asked about: of the others only those solved more than once
     *                              are read
     */
    public function ofPlayer(string $playerId, null|string $excludeTimeId = null, null|SolveMoment $before = null, null|string $puzzleId = null): null|PlayerUsualChange
    {
        return $this->read($playerId, $excludeTimeId, $before, $puzzleId, mustBeReadable: false);
    }

    private function read(string $playerId, null|string $excludeTimeId, null|SolveMoment $before, null|string $puzzleId, bool $mustBeReadable): null|PlayerUsualChange
    {
        $params = ['playerId' => $playerId, ...PredictionModelParametersProvider::USUAL_CHANGE_PARAMS];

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

        /** @var array{model: null|string, solves: null|string}|false $row */
        $row = $this->database->fetchAssociative(self::statement($excludeTimeId !== null, $before !== null, $puzzleId !== null), $params);
        $model = PredictionModelParametersProvider::usualChangeFromJson($row !== false ? $row['model'] : null);

        if ($row === false || $model === null) {
            if ($mustBeReadable && $row !== false && $row['model'] !== null) {
                throw new RuntimeException('The v13 fit is stored but cannot be read');
            }

            return null;
        }

        $history = new UsualChangeHistory();
        /** @var list<array{0: string, 1: int, 2: int|float, 3: int|float, 4: null|int, 5: null|int}> $solves */
        $solves = $row['solves'] !== null ? json_decode($row['solves'], true, flags: JSON_THROW_ON_ERROR) : [];

        foreach ($solves as [$puzzle, $seconds, $solved, $tracked, $v12, $v7]) {
            $history->add($puzzle, $seconds, (float) $solved, (float) $tracked, $v12, $v7);
        }

        return new PlayerUsualChange($model, $history, UsualChange::epoch($this->clock->now()), $before);
    }

    /**
     * The statement (expects :playerId and PredictionModelParametersProvider::USUAL_CHANGE_PARAMS; with $exclude
     * :excludeTimeId, with $before :solvedAt and :trackedAt, with $onePuzzle :puzzleId) - public for EXPLAIN on a production
     * copy.
     */
    public static function statement(bool $exclude, bool $before, bool $onePuzzle): string
    {
        $known = ($exclude ? ' AND pst.id <> :excludeTimeId' : '')
            . ($before ? ' AND (COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at) < (CAST(:solvedAt AS timestamp), CAST(:trackedAt AS timestamp)) AND pst.tracked_at <= CAST(:trackedAt AS timestamp)' : '');
        $needed = $onePuzzle ? 'WHERE pst.solves > 1 OR pst.puzzle_id = :puzzleId' : '';

        // Nothing but the fit's row is read while there is no fit
        return 'SELECT fit.parameters AS model, (
                SELECT json_agg(json_build_array(
                    pst.puzzle_id, pst.seconds_to_solve, EXTRACT(EPOCH FROM pst.solved_at), EXTRACT(EPOCH FROM pst.tracked_at), own_row.predicted_seconds, first_row.predicted_seconds
                ) ORDER BY pst.solved_at, pst.tracked_at, pst.id)
                FROM (
                    SELECT pst.id, pst.puzzle_id, pst.seconds_to_solve, pst.tracked_at, COALESCE(pst.finished_at, pst.tracked_at) AS solved_at,
                        count(*) OVER (PARTITION BY pst.puzzle_id) AS solves
                    FROM puzzle_solving_time pst
                    WHERE pst.player_id = :playerId
                        AND ' . OwnRecordSql::countsAsResult('pst') . "
                        {$known}
                ) pst
                " . UsualChangeSql::predictionJoins('pst') . "
                {$needed}
            ) AS solves
            FROM (" . PredictionModelParametersProvider::USUAL_CHANGE_SQL . ') fit';
    }
}
