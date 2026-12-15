<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelParametersProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecentPuzzleTimes;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RepeatResiduals;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\StatisticalInputsSql;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use SpeedPuzzling\Web\Value\PictureLookalikes;
use SpeedPuzzling\Web\Value\PiecesGroup;
use SpeedPuzzling\Web\Value\PredictionsSideBySide;
use SpeedPuzzling\Web\Value\RepeatCorrectionInputs;
use SpeedPuzzling\Web\Value\RepeatRefinementInputs;
use SpeedPuzzling\Web\Value\SolveConditions;
use SpeedPuzzling\Web\Value\SolveMoment;
use SpeedPuzzling\Web\Value\SolvingTimePrediction;
use SpeedPuzzling\Web\Value\TimePredictionSource;

/**
 * The candidate model's (CandidatePredictionCalculator::MODEL_VERSION, v7 - the shown model while PREDICTION_SHOWN_MODEL
 * = v7, side by side otherwise) prediction of a solve being added now - asked by SolvingTimePredictor in a savepoint of
 * its own: one statement, never part of the statistical model's readers (their statements are exactly what they are
 * without the candidate). Null when the candidate was never fitted.
 *
 * A first try: the statistical inputs once more with the candidate's columns (StatisticalInputsSql::CANDIDATE_COLUMNS),
 * the size curve's (candidatePaceColumns() - by the player's own index), the taste factor's (CANDIDATE_TASTE_COLUMNS: the
 * player's latest taste state, the picture's factors and look-alike numbers - PictureLookalikes::JOINS, v6) and its fit. A repeat: the shown centre with the candidate's window (the player's repeat spread and the days since the
 * last solve).
 *
 * While the candidate is the SHOWN model (PREDICTION_SHOWN_MODEL = v7, ShownPredictionModel) its statement and its two
 * calculations - firstTryOf(), repeatOf() - are also what every shown reader computes with (GetPlayerPrediction,
 * GetPlayerPredictions, GetPersonalEstimates): the shown numbers are exactly the side-by-side row's.
 */
readonly final class GetCandidatePrediction
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private CandidatePredictionCalculator $calculator = new CandidatePredictionCalculator(),
    ) {
    }

    /**
     * The candidate's prediction of an added time - and of a repeat also v8's and v9's, deferred (null without the fit's
     * v8 repeat model / v9 correction): [v7, v8, v9]; null = the candidate has no fit. v8 is a closure so that the caller
     * runs its extra statement (the first-try view) in a savepoint of its own: a failing v8 costs only v8's row, never
     * v7's (SolvingTimePredictor); v9 is one more on v8's result with one small statement of its own (its inputs), in a
     * savepoint of its own too: a failing v9 costs only v9's row; v10 the same, in its own; v11 moves v10's result, in its
     * own: [v7, v8, v9, v10, v11].
     *
     * @return null|array{0: SolvingTimePrediction, 1: null|Closure(): (null|SolvingTimePrediction), 2: null|Closure(SolvingTimePrediction): (null|SolvingTimePrediction), 3: null|Closure(SolvingTimePrediction): (null|SolvingTimePrediction), 4: null|Closure(SolvingTimePrediction): (null|SolvingTimePrediction)}
     */
    public function forAddedTime(
        string $playerId,
        string $puzzleId,
        PredictionsSideBySide $shown,
        SolveConditions $conditions,
        null|string $excludeTimeId = null,
        null|SolveMoment $before = null,
    ): null|array {
        if ($shown->firstTry === false) {
            $personal = $shown->statistical->result;

            return $personal !== null ? $this->repeat($playerId, $puzzleId, $personal, $excludeTimeId, $before) : null;
        }

        $row = $this->firstTryRow($playerId, $puzzleId);
        $parameters = $row !== null ? self::parametersOf($row) : null;

        if ($row === null || $parameters === null) {
            return null;
        }

        $prediction = $this->firstTryOf($row, $parameters, $conditions);

        return [
            $prediction !== null
                ? SolvingTimePrediction::predicted($prediction, TimePredictionSource::Live, CandidatePredictionCalculator::MODEL_VERSION)
                : SolvingTimePrediction::notPredictable(TimePredictionSource::Live, CandidatePredictionCalculator::MODEL_VERSION),
            null,
            null,
            null,
            null,
        ];
    }

    /**
     * The candidate's one-puzzle statement: every input of a first try of the player on the puzzle now and the candidate's
     * fit (candidate_parameters); $withShownParameters also the statistical model's (model_parameters) - for a shown
     * reader that falls back to the statistical model while the candidate has no fit. $withRepeatVolumes also v9's
     * player inputs (StatisticalInputsSql::repeatVolumeColumns() - a reader that shows v9), counted without
     * $excludeTimeId and before $before like the reader's own solves; $withLongMiss also v10's long-break residuals
     * (StatisticalInputsSql::repeatLongMissColumn() - a reader that shows v10). Null = no such puzzle.
     *
     * @return null|array<string, mixed>
     */
    public function firstTryRow(string $playerId, string $puzzleId, bool $withShownParameters = false, bool $withRepeatVolumes = false, null|string $excludeTimeId = null, null|SolveMoment $before = null, bool $withLongMiss = false): null|array
    {
        $joins = StatisticalInputsSql::JOINS . StatisticalInputsSql::lateralPaceJoins() . StatisticalInputsSql::imageEstimateJoins(outOfFoldOnly: false) . PictureLookalikes::JOINS . StatisticalInputsSql::CANDIDATE_JOINS;
        $params = [
            'playerId' => $playerId,
            'puzzleId' => $puzzleId,
            'candidateModelVersion' => CandidatePredictionCalculator::MODEL_VERSION,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ];
        $shownParameters = '';

        if ($withShownParameters) {
            $shownParameters = ', (' . PredictionModelParametersProvider::SQL . ') AS model_parameters';
            $params['modelVersion'] = TimePredictionCalculator::MODEL_VERSION;
        }

        if ($withRepeatVolumes) {
            $shownParameters .= ', ' . StatisticalInputsSql::repeatVolumeColumns($excludeTimeId !== null, $before !== null);
            $params += self::momentParams($excludeTimeId, $before);
        }

        if ($withRepeatVolumes && $withLongMiss) {
            $shownParameters .= ', ' . StatisticalInputsSql::repeatLongMissColumn($excludeTimeId !== null, $before !== null);
        }

        /** @var array<string, mixed>|false $row */
        $row = $this->database->executeQuery('
            SELECT ' . StatisticalInputsSql::COLUMNS . ', ' . StatisticalInputsSql::IMAGE_ESTIMATE_COLUMNS . ', ' . StatisticalInputsSql::CANDIDATE_COLUMNS . ', ' . StatisticalInputsSql::CANDIDATE_TASTE_COLUMNS . ',
                ' . StatisticalInputsSql::candidatePaceColumns() . ',
                (' . PredictionModelParametersProvider::CANDIDATE_SQL . ') AS candidate_parameters' . $shownParameters . '
            FROM puzzle p
            ' . $joins . '
            WHERE p.id = :puzzleId
        ', $params)->fetchAssociative();

        return $row !== false ? $row : null;
    }

    /**
     * The candidate's fit on a row (candidate_parameters) - null = never fitted.
     *
     * @param array<string, mixed> $row
     */
    public static function parametersOf(array $row): null|CandidateModelParameters
    {
        return PredictionModelParametersProvider::candidateFromJson(is_string($row['candidate_parameters'] ?? null) ? $row['candidate_parameters'] : null);
    }

    /**
     * The candidate's first try from a row carrying every candidate column (firstTryRow(), or a bulk row with the player's
     * columns - StatisticalInputsSql::withPlayerColumns()): the one calculation of every candidate first try read live,
     * the side-by-side row's and the shown reader's alike.
     *
     * @param array<string, mixed> $row
     */
    public function firstTryOf(array $row, CandidateModelParameters $parameters, SolveConditions $conditions = new SolveConditions()): null|TimePredictionResult
    {
        return $this->calculator->firstTry(StatisticalInputsSql::hydrateCandidateInputs($row, $parameters), $parameters, $conditions);
    }

    /**
     * The candidate's repeat: the statistical model's personal centre with the candidate's gap offset and window - the one
     * calculation of every candidate repeat read live ($repeatSpread = TimePredictionCalculator::playerSpread() of the
     * player's RepeatResiduals before the solve, $gapDays since their last solve of the puzzle).
     */
    public function repeatOf(TimePredictionResult $personal, float $repeatSpread, int $piecesCount, int $gapDays, CandidateModelParameters $parameters): TimePredictionResult
    {
        return $this->calculator->repeatWindow($personal, $repeatSpread, PiecesGroup::fromPiecesCount($piecesCount), $gapDays, $parameters);
    }

    /**
     * v8's repeat (RepeatSkillModel) - the one calculation of every v8 repeat read live: the statistical centre, the
     * candidate's first-try view of the puzzle from its one-puzzle row ($firstTryRow: firstTryRow(), or a bulk row with
     * the player's columns; null = none - v7's repeat then), the player's repeat spread, the days since their last solve
     * and their solves of the puzzle so far. Null = the fit has no v8 repeat model.
     *
     * @param null|array<string, mixed> $firstTryRow
     */
    public function skillRepeatOf(TimePredictionResult $personal, null|array $firstTryRow, float $repeatSpread, int $piecesCount, int $gapDays, int $previousSolves, CandidateModelParameters $parameters): null|TimePredictionResult
    {
        if ($parameters->repeatSkill === null) {
            return null;
        }

        $view = $firstTryRow !== null ? $this->calculator->firstTryView(StatisticalInputsSql::hydrateCandidateInputs($firstTryRow, $parameters), $parameters) : null;

        return $this->calculator->skillRepeat($personal, $view, $repeatSpread, PiecesGroup::fromPiecesCount($piecesCount), $gapDays, $previousSolves, $parameters);
    }

    /**
     * v9's repeat (RepeatCorrectionModel) - the one calculation of every v9 repeat read live: v8's repeat ($skillRepeat,
     * skillRepeatOf()'s result) moved by the correction, its inputs from a row carrying
     * StatisticalInputsSql::repeatVolumeColumns() and the puzzle's masked brand (repeat_brand_id). Null = the fit has no
     * v9 correction, or the row has no volumes.
     *
     * @param null|array<string, mixed> $row
     */
    public function correctedRepeatOf(TimePredictionResult $skillRepeat, null|array $row, float $repeatSpread, int $piecesCount, int $gapDays, int $previousSolves, CandidateModelParameters $parameters): null|TimePredictionResult
    {
        if ($parameters->repeatCorrection === null || $row === null) {
            return null;
        }

        $inputs = RepeatCorrectionInputs::fromRow($row, $previousSolves, $gapDays, $repeatSpread, $piecesCount, null);

        return $inputs !== null ? $this->calculator->correctedRepeat($skillRepeat, $inputs, $parameters) : null;
    }

    /**
     * v10's repeat (README "Candidate v10") - the one calculation of every v10 repeat read live: correctedRepeatOf()'s
     * inputs plus the player's own terms - the bias from their last residuals ($recentResiduals, RepeatResiduals::fromJson()
     * of the reader's own statement), the long miss from the row's repeat_long_pairs
     * (StatisticalInputsSql::repeatLongMissColumn()). Null = the fit has no v10 correction, or the row lacks the columns.
     *
     * @param null|array<string, mixed> $row
     * @param list<float> $recentResiduals
     */
    public function playerCorrectedRepeatOf(TimePredictionResult $skillRepeat, null|array $row, array $recentResiduals, float $repeatSpread, int $piecesCount, int $gapDays, int $previousSolves, CandidateModelParameters $parameters): null|TimePredictionResult
    {
        if ($parameters->repeatCorrectionV10 === null || $row === null) {
            return null;
        }

        $inputs = RepeatCorrectionInputs::fromRow($row, $previousSolves, $gapDays, $repeatSpread, $piecesCount, $recentResiduals);

        return $inputs !== null ? $this->calculator->playerCorrectedRepeat($skillRepeat, $inputs, $parameters) : null;
    }

    /**
     * v11's repeat (RepeatRefinementModel, README "Candidate v11") - the one calculation of every v11 repeat read live: v10's
     * repeat ($playerCorrectedRepeat, playerCorrectedRepeatOf()'s result) moved by the player's own last times on the puzzle
     * (RecentPuzzleTimes; $times oldest first - the last ones are enough - and the last two moments) and by the pace of the
     * statistical centre ($personal). Null = the fit has no v11 refinement, or no earlier time.
     *
     * @param list<int> $times
     */
    public function refinedRepeatOf(TimePredictionResult $playerCorrectedRepeat, TimePredictionResult $personal, array $times, null|string $lastSolvedAt, null|string $previousSolvedAt, float $repeatSpread, int $piecesCount, int $gapDays, CandidateModelParameters $parameters): null|TimePredictionResult
    {
        $recentLog = RecentPuzzleTimes::recentLog($times);

        if ($parameters->repeatRefinement === null || $recentLog === null) {
            return null;
        }

        return $this->calculator->refinedRepeat($playerCorrectedRepeat, new RepeatRefinementInputs(
            $recentLog,
            RecentPuzzleTimes::gapDays(RecentPuzzleTimes::epoch($previousSolvedAt), RecentPuzzleTimes::epoch($lastSolvedAt)),
            $personal->predictedSeconds,
            $gapDays,
            $piecesCount,
            $repeatSpread,
            PiecesGroup::fromPiecesCount($piecesCount),
        ), $parameters);
    }

    /**
     * The player's last RecentPuzzleTimes::COUNT times on the puzzle before an added one (the personal prediction's rows),
     * oldest first, and the moments of the last two - v11's own statement, inside its own savepoint.
     *
     * @return array{0: list<int>, 1: null|string, 2: null|string}
     */
    private function recentTimes(string $playerId, string $puzzleId, null|string $excludeTimeId, null|SolveMoment $before): array
    {
        $exclude = $excludeTimeId !== null ? 'AND pst.id != :excludeTimeId' : '';
        $beforeCondition = $before !== null
            ? 'AND (COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at) < (CAST(:solvedAt AS timestamp), CAST(:trackedAt AS timestamp))'
            : '';

        /** @var list<array{seconds_to_solve: int|string, solved_at: string}> $rows */
        $rows = $this->database->fetchAllAssociative("
            SELECT pst.seconds_to_solve, COALESCE(pst.finished_at, pst.tracked_at) AS solved_at
            FROM puzzle_solving_time pst
            WHERE pst.player_id = :playerId
                AND pst.puzzle_id = :puzzleId
                AND pst.puzzling_type = 'solo'
                AND pst.suspicious = false
                AND pst.seconds_to_solve IS NOT NULL
                AND pst.unboxed = false
                {$exclude}
                {$beforeCondition}
            ORDER BY COALESCE(pst.finished_at, pst.tracked_at) DESC, pst.tracked_at DESC
            LIMIT " . RecentPuzzleTimes::COUNT, ['playerId' => $playerId, 'puzzleId' => $puzzleId, ...self::momentParams($excludeTimeId, $before)]);

        return [
            array_map(static fn (array $row): int => (int) $row['seconds_to_solve'], array_reverse($rows)),
            $rows[0]['solved_at'] ?? null,
            $rows[1]['solved_at'] ?? null,
        ];
    }

    /**
     * v9's inputs of an added repeat (StatisticalInputsSql::repeatVolumeColumns() and the puzzle's masked brand) - one
     * small statement, only for a fit with v9's correction, inside v9's own savepoint (SolvingTimePredictor).
     *
     * @return null|array<string, mixed>
     */
    private function repeatInputsRow(string $playerId, string $puzzleId, null|string $excludeTimeId, null|SolveMoment $before): null|array
    {
        /** @var array<string, mixed>|false $row */
        $row = $this->database->fetchAssociative('
            SELECT
                (SELECT CASE WHEN ' . StatisticalInputsSql::NOT_SECRET . ' THEN p.manufacturer_id END FROM puzzle p WHERE p.id = :puzzleId) AS repeat_brand_id,
                ' . StatisticalInputsSql::repeatVolumeColumns($excludeTimeId !== null, $before !== null) . '
        ', [
            'playerId' => $playerId,
            'puzzleId' => $puzzleId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ...self::momentParams($excludeTimeId, $before),
        ]);

        return $row !== false ? $row : null;
    }

    /**
     * v10's long-break residuals of an added repeat (StatisticalInputsSql::repeatLongMissColumn() alone) - one small
     * statement inside v10's own savepoint; the rest of its inputs is v9's row.
     *
     * @return array<string, mixed>
     */
    private function longMissRow(string $playerId, null|string $excludeTimeId, null|SolveMoment $before): array
    {
        /** @var array<string, mixed>|false $row */
        $row = $this->database->fetchAssociative(
            'SELECT ' . StatisticalInputsSql::repeatLongMissColumn($excludeTimeId !== null, $before !== null),
            ['playerId' => $playerId, ...self::momentParams($excludeTimeId, $before)],
        );

        return $row !== false ? $row : [];
    }

    /**
     * @return array<string, string>
     */
    private static function momentParams(null|string $excludeTimeId, null|SolveMoment $before): array
    {
        $params = [];

        if ($excludeTimeId !== null) {
            $params['excludeTimeId'] = $excludeTimeId;
        }

        if ($before !== null) {
            $params['solvedAt'] = $before->solvedAt->format('Y-m-d H:i:s');
            $params['trackedAt'] = $before->trackedAt->format('Y-m-d H:i:s');
        }

        return $params;
    }

    /**
     * @return null|array{0: SolvingTimePrediction, 1: null|Closure(): (null|SolvingTimePrediction), 2: null|Closure(SolvingTimePrediction): (null|SolvingTimePrediction), 3: null|Closure(SolvingTimePrediction): (null|SolvingTimePrediction), 4: null|Closure(SolvingTimePrediction): (null|SolvingTimePrediction)}
     */
    private function repeat(string $playerId, string $puzzleId, TimePredictionResult $personal, null|string $excludeTimeId, null|SolveMoment $before): null|array
    {
        $exclude = $excludeTimeId !== null ? 'AND pst.id != :excludeTimeId' : '';
        $beforeCondition = $before !== null
            ? 'AND (COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at) < (CAST(:solvedAt AS timestamp), CAST(:trackedAt AS timestamp))'
            : '';
        $params = [
            'playerId' => $playerId,
            'puzzleId' => $puzzleId,
            'candidateModelVersion' => CandidatePredictionCalculator::MODEL_VERSION,
            ...self::momentParams($excludeTimeId, $before),
        ];

        // The last solve: the personal prediction's rule (solo, not suspicious, not unboxed)
        /** @var array{candidate_parameters: null|string, repeats: null|string, last_solved: null|string, pieces_count: null|int|string}|false $row */
        $row = $this->database->fetchAssociative('
            SELECT
                (' . PredictionModelParametersProvider::CANDIDATE_SQL . ') AS candidate_parameters,
                (' . RepeatResiduals::sql($excludeTimeId !== null, $before !== null) . ") AS repeats,
                (
                    SELECT max(COALESCE(pst.finished_at, pst.tracked_at))
                    FROM puzzle_solving_time pst
                    WHERE pst.player_id = :playerId
                        AND pst.puzzle_id = :puzzleId
                        AND pst.puzzling_type = 'solo'
                        AND pst.suspicious = false
                        AND pst.seconds_to_solve IS NOT NULL
                        AND pst.unboxed = false
                        {$exclude}
                        {$beforeCondition}
                ) AS last_solved,
                (SELECT pieces_count FROM puzzle WHERE id = :puzzleId) AS pieces_count
        ", $params);

        $parameters = $row !== false ? PredictionModelParametersProvider::candidateFromJson($row['candidate_parameters']) : null;

        if ($row === false || $parameters === null || $row['last_solved'] === null || $row['pieces_count'] === null) {
            return null;
        }

        $gapDays = TimePredictionCalculator::gapDays($before->solvedAt ?? $this->clock->now(), new DateTimeImmutable($row['last_solved']));
        $residuals = RepeatResiduals::fromJson($row['repeats']);
        $spread = TimePredictionCalculator::playerSpread($residuals);
        $window = $this->repeatOf($personal, $spread, (int) $row['pieces_count'], $gapDays, $parameters);
        $piecesCount = (int) $row['pieces_count'];
        $previousSolves = (int) $personal->personalSolveCount;
        // v8: the first-try view as of now (a live add is solved today or yesterday - the stored evidence is now's)
        $skill = $parameters->repeatSkill !== null
            ? function () use ($personal, $playerId, $puzzleId, $spread, $piecesCount, $gapDays, $previousSolves, $parameters): null|SolvingTimePrediction {
                $result = $this->skillRepeatOf($personal, $this->firstTryRow($playerId, $puzzleId), $spread, $piecesCount, $gapDays, $previousSolves, $parameters);

                return $result !== null ? SolvingTimePrediction::predicted($result, TimePredictionSource::Live, CandidatePredictionCalculator::REPEAT_SKILL_VERSION) : null;
            }
            : null;

        // v9: v8's repeat corrected - its inputs (the player's solo and pair / team volume before the solve, the puzzle's
        // masked brand) by one small statement of its own, run inside v9's own savepoint: whatever fails there costs only
        // v9's row, never v7's or v8's (with v8 shown, its shown prediction)
        // v9's inputs row, kept for v10 (it reads the same volumes and brand - only its long-break residuals are its own)
        $inputsRow = null;
        $corrected = $skill !== null && $parameters->repeatCorrection !== null
            ? function (SolvingTimePrediction $skillRepeat) use ($playerId, $puzzleId, $spread, $piecesCount, $gapDays, $previousSolves, $parameters, $excludeTimeId, $before, &$inputsRow): null|SolvingTimePrediction {
                $inputsRow = $this->repeatInputsRow($playerId, $puzzleId, $excludeTimeId, $before);
                $result = $skillRepeat->result !== null
                    ? $this->correctedRepeatOf($skillRepeat->result, $inputsRow, $spread, $piecesCount, $gapDays, $previousSolves, $parameters)
                    : null;

                return $result !== null ? SolvingTimePrediction::predicted($result, TimePredictionSource::Live, CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION) : null;
            }
            : null;

        // v10: the same with the player's own terms - v9's inputs row (read again only when v9 did not run or failed) and
        // one statement of its own (the long-break residuals), in its own savepoint
        $playerCorrected = $skill !== null && $parameters->repeatCorrectionV10 !== null
            ? function (SolvingTimePrediction $skillRepeat) use ($playerId, $puzzleId, $residuals, $spread, $piecesCount, $gapDays, $previousSolves, $parameters, $excludeTimeId, $before, &$inputsRow): null|SolvingTimePrediction {
                if ($skillRepeat->result === null) {
                    return null;
                }

                $row = $inputsRow ?? $this->repeatInputsRow($playerId, $puzzleId, $excludeTimeId, $before);
                $result = $row !== null
                    ? $this->playerCorrectedRepeatOf($skillRepeat->result, [...$row, ...$this->longMissRow($playerId, $excludeTimeId, $before)], $residuals, $spread, $piecesCount, $gapDays, $previousSolves, $parameters)
                    : null;

                return $result !== null ? SolvingTimePrediction::predicted($result, TimePredictionSource::Live, CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION) : null;
            }
            : null;

        // v11: v10's repeat ($playerCorrectedRepeat - its closure's result) moved by the player's last times on the puzzle, with
        // one small statement of its own (the puzzle's few rows of the player), in its own savepoint
        $refined = $playerCorrected !== null && $parameters->repeatRefinement !== null
            ? function (SolvingTimePrediction $playerCorrectedRepeat) use ($playerId, $puzzleId, $personal, $spread, $piecesCount, $gapDays, $parameters, $excludeTimeId, $before): null|SolvingTimePrediction {
                if ($playerCorrectedRepeat->result === null) {
                    return null;
                }

                [$times, $lastSolvedAt, $previousSolvedAt] = $this->recentTimes($playerId, $puzzleId, $excludeTimeId, $before);
                $result = $this->refinedRepeatOf($playerCorrectedRepeat->result, $personal, $times, $lastSolvedAt, $previousSolvedAt, $spread, $piecesCount, $gapDays, $parameters);

                return $result !== null ? SolvingTimePrediction::predicted($result, TimePredictionSource::Live, CandidatePredictionCalculator::REFINED_REPEAT_VERSION) : null;
            }
            : null;

        return [
            SolvingTimePrediction::predicted($window, TimePredictionSource::Live, CandidatePredictionCalculator::MODEL_VERSION),
            $skill,
            $corrected,
            $playerCorrected,
            $refined,
        ];
    }
}
