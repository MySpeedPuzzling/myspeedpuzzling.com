<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionReconstructor;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\ReconstructionScopeProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Value\PredictionsSideBySide;
use SpeedPuzzling\Web\Value\SolveMoment;
use SpeedPuzzling\Web\Value\SolvingTimePrediction;
use SpeedPuzzling\Web\Value\TimePredictionMethod;
use SpeedPuzzling\Web\Value\TimePredictionSource;
use Throwable;

/**
 * The prediction stored on a solving time - what we predicted for that solve at that moment.
 */
readonly final class GetSolvingTimePrediction
{
    public function __construct(
        private Connection $database,
        private PredictionReconstructor $predictionReconstructor,
        private ReconstructionScopeProvider $scopeProvider,
        private GetPlayerOwnRecord $getPlayerOwnRecord,
        private GetPlayerUsualChange $getPlayerUsualChange,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * What was predicted for this solve - for the recap page and the API POST response. The stored prediction when
     * there is one - a back-dated add stores its reconstruction in the same request too. Only while the time is still
     * pending (that reconstruction failed and waits for the background message) it is computed now by the very path
     * that will store it (PredictionReconstructor, the shown model of ReconstructionScope) - so it shows exactly what is
     * stored a moment later, unless the data changes in between.
     */
    public function resultForTime(string $timeId): null|TimePredictionResult
    {
        $stored = $this->byTimeId($timeId);

        if ($stored !== null) {
            return $stored->result;
        }

        // Solo only: the fallback reconstructs the tracker's SOLO prediction - for a pair/team time that would be a
        // solo number shown as theirs (their shown prediction is the frozen `group_shown` row, GetGroupShownPrediction)
        /** @var false|null|string $playerId */
        $playerId = $this->database->fetchOne(
            "SELECT player_id FROM puzzle_solving_time WHERE id = :timeId AND puzzling_type = 'solo'",
            ['timeId' => $timeId],
        );

        // An imported event result nobody has claimed yet is nobody's - no prediction
        // (docs/features/event-results-import/README.md); a pair/team time: never the solo fallback
        if (!is_string($playerId)) {
            return null;
        }

        $scope = $this->scopeProvider->current();
        $sideBySide = $this->predictionReconstructor->reconstructSideBySide($playerId, [$timeId], withCandidate: $scope->withCandidate())[$timeId] ?? null;

        if ($sideBySide !== null && $scope->shown->hasOwnRecord()) {
            $sideBySide = $sideBySide->withOwnRecord($this->ownRecordOf($playerId, $timeId, $sideBySide->ownRecordBase()?->result), TimePredictionSource::Reconstructed);
        }

        if ($sideBySide !== null && $scope->shown->hasUsualChange()) {
            $sideBySide = $sideBySide->withUsualChange($this->usualChangeOf($playerId, $timeId, $sideBySide), TimePredictionSource::Reconstructed);
        }

        return $sideBySide?->shown($scope->shown)?->result;
    }

    /**
     * v12's prediction of the time on its base - what the backfill will store (OwnRecordReconstructor reads the same rows).
     * False = failed (logged), most likely the failure that left the time pending: nothing is shown, the page stays.
     */
    private function ownRecordOf(string $playerId, string $timeId, null|TimePredictionResult $base): null|false|TimePredictionResult
    {
        /** @var false|array{puzzle_id: string, pieces_count: int|string, unboxed: bool, solved_at: string, tracked_at: string} $solve */
        $solve = $base !== null
            ? $this->database->fetchAssociative('SELECT pst.puzzle_id, p.pieces_count, pst.unboxed, COALESCE(pst.finished_at, pst.tracked_at) AS solved_at, pst.tracked_at FROM puzzle_solving_time pst JOIN puzzle p ON p.id = pst.puzzle_id WHERE pst.id = :timeId', ['timeId' => $timeId])
            : false;

        if ($base === null || $solve === false || $solve['unboxed']) {
            return null;
        }

        try {
            return $this->getPlayerOwnRecord->ofSolve(
                $playerId,
                $solve['puzzle_id'],
                (int) $solve['pieces_count'],
                $base,
                new SolveMoment(new DateTimeImmutable($solve['solved_at']), new DateTimeImmutable($solve['tracked_at'])),
                $timeId,
            );
        } catch (Throwable $e) {
            $this->logger->warning('Could not compute the v12 prediction of a pending solving time - nothing shown until the backfill', [
                'timeId' => $timeId,
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * v13's prediction of the time on v12's repeat - what the backfill will store (UsualChangeReconstructor). False = failed
     * (logged), like v12's.
     */
    private function usualChangeOf(string $playerId, string $timeId, PredictionsSideBySide $sideBySide): null|false|TimePredictionResult
    {
        [$v12, $v7] = [$sideBySide->ownRecord?->result, $sideBySide->candidate?->result];

        if ($v12 === null || $v7 === null || $v12->isPersonalized === false || $v7->isPersonalized === false) {
            return null;
        }

        try {
            /** @var false|array{puzzle_id: string, solved_at: string, tracked_at: string} $solve */
            $solve = $this->database->fetchAssociative('SELECT puzzle_id, COALESCE(finished_at, tracked_at) AS solved_at, tracked_at FROM puzzle_solving_time WHERE id = :timeId', ['timeId' => $timeId]);

            return $solve !== false
                ? $this->getPlayerUsualChange->ofSolve($playerId, $solve['puzzle_id'], $v12, $v7->predictedSeconds, new SolveMoment(new DateTimeImmutable($solve['solved_at']), new DateTimeImmutable($solve['tracked_at'])), $timeId)
                : null;
        } catch (Throwable $e) {
            $this->logger->warning('Could not compute the v13 prediction of a pending solving time - nothing shown until the backfill', [
                'timeId' => $timeId,
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * Null when the time was not evaluated (yet): group times, times without seconds, and solo
     * times waiting for the backfill.
     */
    public function byTimeId(string $timeId): null|SolvingTimePrediction
    {
        /** @var false|array{predictable: null|bool, prediction_method: null|string, predicted_seconds: null|int|string, predicted_range_low_seconds: null|int|string, predicted_range_high_seconds: null|int|string, predicted_range80_low_seconds: null|int|string, predicted_range80_high_seconds: null|int|string, predicted_attempt_number: null|int|string, prediction_last_time_seconds: null|int|string, prediction_source: null|string, prediction_model_version: null|int|string} $row */
        $row = $this->database->fetchAssociative(
            <<<'SQL'
            SELECT predictable, prediction_method, predicted_seconds, predicted_range_low_seconds,
                predicted_range_high_seconds, predicted_range80_low_seconds, predicted_range80_high_seconds,
                predicted_attempt_number, prediction_last_time_seconds,
                prediction_source, prediction_model_version
            FROM puzzle_solving_time
            WHERE id = :timeId
            SQL,
            ['timeId' => $timeId],
        );

        if ($row === false || $row['predictable'] === null || $row['prediction_source'] === null || $row['prediction_model_version'] === null) {
            return null;
        }

        $source = TimePredictionSource::from($row['prediction_source']);
        $modelVersion = (int) $row['prediction_model_version'];

        if (
            $row['predictable'] === false
            || $row['predicted_seconds'] === null
            || $row['predicted_range_low_seconds'] === null
            || $row['predicted_range_high_seconds'] === null
        ) {
            return SolvingTimePrediction::notPredictable($source, $modelVersion);
        }

        $isPersonalized = $row['prediction_method'] === TimePredictionMethod::Personal->value;
        $attemptNumber = $row['predicted_attempt_number'] !== null ? (int) $row['predicted_attempt_number'] : null;

        return SolvingTimePrediction::predicted(
            new TimePredictionResult(
                predictedSeconds: (int) $row['predicted_seconds'],
                rangeLowSeconds: (int) $row['predicted_range_low_seconds'],
                rangeHighSeconds: (int) $row['predicted_range_high_seconds'],
                difficultyForPlayer: 0.0,
                isPersonalized: $isPersonalized,
                personalSolveCount: $isPersonalized && $attemptNumber !== null ? $attemptNumber - 1 : null,
                predictedAttemptNumber: $isPersonalized ? $attemptNumber : null,
                lastTimeSeconds: $isPersonalized && $row['prediction_last_time_seconds'] !== null ? (int) $row['prediction_last_time_seconds'] : null,
                range80LowSeconds: $row['predicted_range80_low_seconds'] !== null ? (int) $row['predicted_range80_low_seconds'] : null,
                range80HighSeconds: $row['predicted_range80_high_seconds'] !== null ? (int) $row['predicted_range80_high_seconds'] : null,
                calibratedWindow: $modelVersion >= TimePredictionCalculator::FIRST_CALIBRATED_WINDOW_MODEL_VERSION,
            ),
            $source,
            $modelVersion,
        );
    }
}
