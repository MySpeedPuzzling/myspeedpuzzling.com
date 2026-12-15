<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\SolvingTimePredictionRecord;
use SpeedPuzzling\Web\Message\BackfillSolvingTimePredictions;
use SpeedPuzzling\Web\Query\GetCandidatePrediction;
use SpeedPuzzling\Web\Query\GetPlayerOwnRecord;
use SpeedPuzzling\Web\Query\GetPlayerPrediction;
use SpeedPuzzling\Web\Query\GetPlayerUsualChange;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\Savepoint;
use SpeedPuzzling\Web\Value\PredictionInputSolve;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\PredictionsSideBySide;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SolveConditions;
use SpeedPuzzling\Web\Value\SolveMoment;
use SpeedPuzzling\Web\Value\SolvingTimePrediction;
use SpeedPuzzling\Web\Value\TimePredictionSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Throwable;

/**
 * Stores what we predicted for a solve (docs/features/puzzle-intelligence/prediction-history.md). Once stored, the shown
 * prediction is never rewritten - only an edit of what it depends on forgets it.
 *
 * Live when a time is added for today or yesterday: the insights tables are then the state the
 * site showed right before the solve - the new row is not flushed yet, so the sync PuzzleSolved
 * recalculation has not folded it in. A back-dated time would be predicted from tables that already
 * hold everything after its date: it is reconstructed right here, in the same request (PredictionReconstructor with
 * the unsaved time - only data before the solve, the same model and rows the backfill would write), so the recap shows
 * what is stored. Only when that fails the async backfill message makes it. An edited time is already in the tables
 * itself - an edit that invalidated the prediction queues the reconstruction (reconstructIfPending()).
 *
 * Every live prediction is stored twice: as the shown prediction (the columns on the time, without prior-only
 * predictions - SolvingTimePrediction::forDisplay()) and as the statistical predictor's side-by-side row of the
 * current model version (solving_time_prediction). A first try also gets the `image` and `blend` predictors' rows
 * (Insights plan §5.4) - not predictable when the puzzle has no estimate of its current picture (a puzzle added
 * together with its first time never has one; the backfill reconstructs those rows once an out-of-fold estimate
 * exists). All of them go in one multi-row INSERT right after the handler's flush (LivePredictionRowsWriter): plain
 * values computed here - the reads that could fail ran inside the savepoint. Once the candidate model (v4, never shown)
 * is fitted, its row joins them - computed afterwards by its own statement in a savepoint of its own
 * (GetCandidatePrediction), so a failure there costs only that row.
 */
readonly final class SolvingTimePredictor
{
    public function __construct(
        private GetPlayerPrediction $getPlayerPrediction,
        private Connection $connection,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
        private LivePredictionRowsWriter $liveRows,
        private GetCandidatePrediction $getCandidatePrediction,
        private PredictionReconstructor $predictionReconstructor,
        private ReconstructionScopeProvider $scopeProvider,
        private GetPlayerOwnRecord $getPlayerOwnRecord,
        private GetPlayerUsualChange $getPlayerUsualChange,
        // PREDICTION_CANDIDATE_ROWS: the candidate's live row only while on
        #[Autowire(param: 'predictionCandidateRows')]
        private bool $candidateRows = false,
        // PREDICTION_SHOWN_MODEL: v7 = the candidate's prediction is the shown one (and its live row is always written)
        #[Autowire(param: 'predictionShownModel')]
        private string $shownModel = 'v3',
    ) {
    }

    /**
     * Call before persisting a new time.
     */
    public function predictAddedTime(PuzzleSolvingTime $time): void
    {
        if ($time->isPredictionPending() === false) {
            return;
        }

        if (self::isSolvedRecently($time) === false) {
            $this->reconstructAddedTime($time);

            return;
        }

        // A savepoint: a failing read inside the handler's transaction would otherwise abort it,
        // and storing a prediction must never cost the player their time
        $this->connection->beginTransaction();

        try {
            $predictions = $this->getPlayerPrediction->sideBySide(
                $time->tracker()->id->toString(),
                $time->puzzle->id->toString(),
                excludeTimeId: $time->id->toString(),
                before: SolveMoment::of($time->finishedAt, $time->trackedAt),
            );

            $this->connection->commit();
        } catch (Throwable $e) {
            $this->connection->rollBack();

            $this->logger->warning('Could not predict an added solving time - left for the backfill', [
                'timeId' => $time->id->toString(),
                'exception' => $e,
            ]);

            $this->scheduleReconstruction($time);

            return;
        }

        $prediction = $predictions->statistical;
        $now = $this->clock->now();
        $candidateShown = ShownPredictionModel::fromSetting($this->shownModel)->isCandidate();

        $records = [new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Statistical, $prediction->modelVersion, $prediction, $now)];

        if ($predictions->firstTry) {
            // Without an estimate: not predictable, and no estimate named on the row - the backfill's cue to
            // reconstruct it later (GetTimesAwaitingImagePredictions)
            $notPredictable = SolvingTimePrediction::notPredictable(TimePredictionSource::Live);
            $estimate = $predictions->imageEstimate;

            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Image, $prediction->modelVersion, $predictions->image ?? $notPredictable, $now, $estimate);
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Blend, $prediction->modelVersion, $predictions->blend ?? $notPredictable, $now, $estimate);
        }

        // The candidate model: after the statistical predictions, in a savepoint of its own - whatever happens there costs
        // neither the time nor a shown prediction, only the candidate's row (the backfill writes it later). While it is the
        // shown model (PREDICTION_SHOWN_MODEL = v7) its prediction is the shown one - the statistical model's (labelled
        // with its own version) only when the candidate has no fit or failed
        $candidate = $this->candidateRows || $candidateShown ? $this->candidatePrediction($time, $predictions) : null;

        // The shown candidate failed: no statistical prediction frozen in its place - pending, reconstructed in the
        // background (its rows with it)
        if ($candidateShown && $candidate === false) {
            $this->scheduleReconstruction($time);

            return;
        }

        // v8 of a repeat (null = the fit has no v8 repeat model yet): in a savepoint of its own - a failing v8 costs only its
        // row (the backfill writes it later), never v7's row or, while v7 is shown, its shown prediction
        [$candidate, $skillRepeatOf, $correctedRepeatOf, $playerCorrectedRepeatOf, $refinedRepeatOf] = $candidate === false || $candidate === null ? [null, null, null, null, null] : $candidate;
        $skillRepeat = $skillRepeatOf !== null ? $this->skillRepeatPrediction($time, $skillRepeatOf) : null;
        $shownModel = ShownPredictionModel::fromSetting($this->shownModel);
        $skillShown = $shownModel->repeatsAccountForSkill();

        // v8 (or v9, which builds on it) is shown and failed: like a failed shown candidate - pending, reconstructed in the
        // background
        if ($skillShown && $skillRepeat === false) {
            $this->scheduleReconstruction($time);

            return;
        }

        $skillRepeat = $skillRepeat === false ? null : $skillRepeat;
        // v9 of a repeat (null = the fit has no v9 correction yet, or no v8): on v8's prediction, in a savepoint of its own -
        // a failing v9 costs only its row, never v7's or v8's (or, while one of them is shown, the shown prediction)
        $correctedRepeat = $correctedRepeatOf !== null && $skillRepeat !== null ? $this->correctedRepeatPrediction($time, $correctedRepeatOf, $skillRepeat, 'v9') : null;

        // v9 (or v10, which falls back to it) is shown and failed: pending, reconstructed in the background
        if ($shownModel->repeatsAreCorrected() && $correctedRepeat === false) {
            $this->scheduleReconstruction($time);

            return;
        }

        $correctedRepeat = $correctedRepeat === false ? null : $correctedRepeat;
        // v10 of a repeat (null = the fit has no v10 correction yet, or no v8): on v8's prediction, in a savepoint of its
        // own after v9's - a failing v10 costs only its row
        $playerCorrectedRepeat = $playerCorrectedRepeatOf !== null && $skillRepeat !== null ? $this->correctedRepeatPrediction($time, $playerCorrectedRepeatOf, $skillRepeat, 'v10') : null;

        // v10 (or v11, which builds on it) is shown and failed: pending, reconstructed in the background
        if ($shownModel->repeatsHavePlayerTerms() && $playerCorrectedRepeat === false) {
            $this->scheduleReconstruction($time);

            return;
        }

        $playerCorrectedRepeat = $playerCorrectedRepeat === false ? null : $playerCorrectedRepeat;
        // v11 of a repeat (null = the fit has no v11 refinement yet, or no v10): on v10's prediction, in a savepoint of its
        // own - a failing v11 costs only its row
        $refinedRepeat = $refinedRepeatOf !== null && $playerCorrectedRepeat !== null ? $this->correctedRepeatPrediction($time, $refinedRepeatOf, $playerCorrectedRepeat, 'v11') : null;

        // v11 is shown and failed: pending, reconstructed in the background
        if ($shownModel->repeatsAreRefined() && $refinedRepeat === false) {
            $this->scheduleReconstruction($time);

            return;
        }

        $refinedRepeat = $refinedRepeat === false ? null : $refinedRepeat;
        // v12 of either kind (null = no v12 fit, an unboxed solve, or nothing to build it on): v7's first try or v11's repeat
        // with the player's own record, in a savepoint of its own - a failing v12 costs only its row
        $ownRecord = $this->ownRecordPrediction($time, $predictions->firstTry ? $candidate : $refinedRepeat);

        // v12 is shown and failed: pending, reconstructed in the background
        if ($shownModel->hasOwnRecord() && $ownRecord === false) {
            $this->scheduleReconstruction($time);

            return;
        }

        $ownRecord = $ownRecord === false ? null : $ownRecord;
        // v13 of a repeat (null = no v13 fit, or no v12): v12's moved by the player's usual change, in a savepoint of its own -
        // a failing v13 costs only its row
        $usualChange = $predictions->firstTry ? null : $this->usualChangePrediction($time, $ownRecord, $candidate);

        // v13 is shown and failed: pending, reconstructed in the background
        if ($shownModel->hasUsualChange() && $usualChange === false) {
            $this->scheduleReconstruction($time);

            return;
        }

        $usualChange = $usualChange === false ? null : $usualChange;
        // v8 (PREDICTION_SHOWN_MODEL = v8): a repeat shows its v8 prediction - none = the fit has no v8 repeat model yet,
        // v7's then (ShownPredictionModel::effective()); v9 its v9 prediction, else v8's, else v7's; a first try is v7's
        $shownCandidate = match (true) {
            $usualChange !== null && $shownModel->hasUsualChange() => $usualChange,
            $ownRecord !== null && $shownModel->hasOwnRecord() => $ownRecord,
            $refinedRepeat !== null && $shownModel->repeatsAreRefined() => $refinedRepeat,
            $playerCorrectedRepeat !== null && $shownModel->repeatsHavePlayerTerms() => $playerCorrectedRepeat,
            $correctedRepeat !== null && $shownModel->repeatsAreCorrected() => $correctedRepeat,
            $skillRepeat !== null && $skillShown => $skillRepeat,
            default => $candidate,
        };
        $time->recordPrediction(($candidateShown && $shownCandidate !== null ? $shownCandidate : $prediction)->forDisplay(), $now);

        if ($candidate !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, $candidate->modelVersion, $candidate, $now, $predictions->firstTry ? $predictions->imageEstimate : null);
        }

        if ($skillRepeat !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, $skillRepeat->modelVersion, $skillRepeat, $now);
        }

        if ($correctedRepeat !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, $correctedRepeat->modelVersion, $correctedRepeat, $now);
        }

        if ($playerCorrectedRepeat !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, $playerCorrectedRepeat->modelVersion, $playerCorrectedRepeat, $now);
        }

        if ($refinedRepeat !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, $refinedRepeat->modelVersion, $refinedRepeat, $now);
        }

        if ($ownRecord !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, $ownRecord->modelVersion, $ownRecord, $now);
        }

        if ($usualChange !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, $usualChange->modelVersion, $usualChange, $now);
        }

        $this->liveRows->add(...$records);
    }

    /**
     * A back-dated add: the reconstruction the backfill would store a few seconds later, made now - before persist(), in
     * a savepoint (a failing read, also one the reconstructor swallows for the candidate's pass, would otherwise abort
     * the handler's transaction; releasing the savepoint inside the try catches that - and keeps a statistical
     * prediction from being frozen where the candidate failed). Any failure leaves the row pending and queues
     * the async reconstruction, like before: storing a prediction never costs the player their time.
     */
    private function reconstructAddedTime(PuzzleSolvingTime $time): void
    {
        // A named savepoint, not a nested beginTransaction(): DBAL's commit() lowers the nesting level even when releasing
        // the savepoint fails (an aborted transaction), so the rollBack() after it would roll back the handler's own level.
        // Outside a transaction a failed read poisons nothing - no savepoint needed
        $savepoint = $this->connection->isTransactionActive() ? 'back_dated_prediction' : null;

        try {
            if ($savepoint !== null) {
                $this->connection->createSavepoint($savepoint);
            }

            $scope = $this->scopeProvider->current();
            $sideBySide = $this->predictionReconstructor->reconstructUnsaved(
                $time->tracker()->id->toString(),
                self::inputSolveOf($time),
                new SolveConditions(unboxed: $time->unboxed, competition: $time->isAtEvent()),
                withCandidate: $scope->withCandidate(),
            );

            // Fails when a statement failed inside, also one the reconstructor swallowed (the candidate's pass)
            if ($savepoint !== null) {
                $this->connection->releaseSavepoint($savepoint);
                $savepoint = null;
            }

            // v12 on it, in a savepoint of its own: a failure costs only its row (pending while it is shown - shown())
            if ($sideBySide !== null && $scope->withOwnRecord()) {
                $ownRecord = $this->ownRecordPrediction($time, $sideBySide->ownRecordBase());
                $sideBySide = $sideBySide->withOwnRecord($ownRecord instanceof SolvingTimePrediction ? $ownRecord->result : $ownRecord, TimePredictionSource::Reconstructed);
            }

            // ... and v13 on that, the same way
            if ($sideBySide !== null && $scope->withUsualChange()) {
                $usualChange = $this->usualChangePrediction($time, $sideBySide->ownRecord, $sideBySide->candidate);
                $sideBySide = $sideBySide->withUsualChange($usualChange instanceof SolvingTimePrediction ? $usualChange->result : $usualChange, TimePredictionSource::Reconstructed);
            }
        } catch (Throwable $e) {
            if ($savepoint !== null) {
                try {
                    $this->connection->rollbackSavepoint($savepoint);
                } catch (Throwable) {
                    // Never created - nothing to undo
                }
            }

            $this->logger->warning('Could not reconstruct the prediction of a back-dated solving time - left for the backfill', [
                'timeId' => $time->id->toString(),
                'exception' => $e,
            ]);

            $this->scheduleReconstruction($time);

            return;
        }

        $shown = $sideBySide?->shown($scope->shown);

        // Nothing to reconstruct from yet (a first try before the pace history is built), or the shown candidate's pass
        // failed (PredictionsSideBySide::shown()): pending, the backfill comes back
        if ($sideBySide === null || $shown === null) {
            $this->scheduleReconstruction($time);

            return;
        }

        $now = $this->clock->now();
        $time->recordPrediction($shown, $now);
        // Written after the flush that inserts the time, in the same transaction (one multi-row INSERT)
        $this->liveRows->add(...$scope->rowsOfNewTime($time, $sideBySide, $now));
    }

    /**
     * The unsaved time as PredictionReconstructor::fetchPlayerSolves() reads it once saved: the columns are
     * `timestamp(0) without time zone`, read as Unix seconds of the wall time (EXTRACT(EPOCH ...)) - so the wall time to
     * the second, taken as UTC whatever the PHP timezone.
     */
    private static function inputSolveOf(PuzzleSolvingTime $time): PredictionInputSolve
    {
        $epoch = static fn (DateTimeImmutable $moment): float => (float) (new DateTimeImmutable($moment->format('Y-m-d H:i:s'), new DateTimeZone('UTC')))->getTimestamp();

        return new PredictionInputSolve(
            id: $time->id->toString(),
            puzzleId: $time->puzzle->id->toString(),
            piecesCount: $time->puzzle->piecesCount,
            seconds: (int) $time->secondsToSolve,
            firstAttempt: $time->firstAttempt,
            qualifying: !$time->suspicious && !$time->unboxed,
            solved: $epoch($time->finishedAt ?? $time->trackedAt),
            tracked: $epoch($time->trackedAt),
        );
    }

    /**
     * @return null|false|array{0: SolvingTimePrediction, 1: null|Closure(): (null|SolvingTimePrediction), 2: null|Closure(SolvingTimePrediction): (null|SolvingTimePrediction), 3: null|Closure(SolvingTimePrediction): (null|SolvingTimePrediction), 4: null|Closure(SolvingTimePrediction): (null|SolvingTimePrediction)} [v7, a repeat's v8, v9, v10 and v11 still to compute - skillRepeatPrediction(), correctedRepeatPrediction()]; false = it failed (logged); null = the candidate has nothing (no fit)
     */
    private function candidatePrediction(PuzzleSolvingTime $time, PredictionsSideBySide $predictions): null|false|array
    {
        $this->connection->beginTransaction();

        try {
            $candidate = $this->getCandidatePrediction->forAddedTime(
                $time->tracker()->id->toString(),
                $time->puzzle->id->toString(),
                $predictions,
                new SolveConditions(unboxed: $time->unboxed, competition: $time->competition !== null || $time->competitionSeries !== null),
                excludeTimeId: $time->id->toString(),
                before: SolveMoment::of($time->finishedAt, $time->trackedAt),
            );

            $this->connection->commit();

            return $candidate;
        } catch (Throwable $e) {
            $this->connection->rollBack();

            $this->logger->warning('Could not compute the candidate prediction of an added solving time - left for the backfill', [
                'timeId' => $time->id->toString(),
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * v8's prediction of an added repeat, in a savepoint of its own; false = failed (logged).
     *
     * @param Closure(): (null|SolvingTimePrediction) $skillRepeatOf
     */
    private function skillRepeatPrediction(PuzzleSolvingTime $time, Closure $skillRepeatOf): null|false|SolvingTimePrediction
    {
        $this->connection->beginTransaction();

        try {
            $skillRepeat = $skillRepeatOf();

            $this->connection->commit();

            return $skillRepeat;
        } catch (Throwable $e) {
            $this->connection->rollBack();

            $this->logger->warning('Could not compute the v8 repeat prediction of an added solving time - left for the backfill', [
                'timeId' => $time->id->toString(),
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * v9's (or v10's, v11's - $model) prediction of an added repeat (on v8's; v11 on v10's), in a savepoint of its own; false = failed (logged).
     *
     * @param Closure(SolvingTimePrediction): (null|SolvingTimePrediction) $correctedRepeatOf
     */
    private function correctedRepeatPrediction(PuzzleSolvingTime $time, Closure $correctedRepeatOf, SolvingTimePrediction $skillRepeat, string $model): null|false|SolvingTimePrediction
    {
        $this->connection->beginTransaction();

        try {
            $correctedRepeat = $correctedRepeatOf($skillRepeat);

            $this->connection->commit();

            return $correctedRepeat;
        } catch (Throwable $e) {
            $this->connection->rollBack();

            // One message per model: v9's keeps its Sentry issue
            $this->logger->warning(match ($model) {
                'v11' => 'Could not compute the v11 repeat prediction of an added solving time - left for the backfill',
                'v10' => 'Could not compute the v10 repeat prediction of an added solving time - left for the backfill',
                default => 'Could not compute the v9 repeat prediction of an added solving time - left for the backfill',
            }, [
                'timeId' => $time->id->toString(),
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * v12's prediction of an added time on its base (README "Candidate v12"), in a savepoint of its own; false = failed
     * (logged).
     */
    private function ownRecordPrediction(PuzzleSolvingTime $time, null|SolvingTimePrediction $base): null|false|SolvingTimePrediction
    {
        $result = $base?->result;

        if ($result === null || $time->unboxed) {
            return null;
        }

        try {
            $ownRecord = Savepoint::run($this->connection, 'own_record_prediction', fn (): null|TimePredictionResult => $this->getPlayerOwnRecord->ofSolve(
                $time->tracker()->id->toString(),
                $time->puzzle->id->toString(),
                $time->puzzle->piecesCount,
                $result,
                SolveMoment::of($time->finishedAt, $time->trackedAt),
                $time->id->toString(),
            ));

            return $ownRecord !== null ? SolvingTimePrediction::predicted($ownRecord, $base->source, CandidatePredictionCalculator::OWN_RECORD_VERSION) : null;
        } catch (Throwable $e) {
            $this->logger->warning('Could not compute the v12 prediction of an added solving time - left for the backfill', [
                'timeId' => $time->id->toString(),
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * v13's prediction of an added repeat on v12's (README "Candidate v13"), in a savepoint of its own; false = failed
     * (logged).
     */
    private function usualChangePrediction(PuzzleSolvingTime $time, null|SolvingTimePrediction $ownRecord, null|SolvingTimePrediction $candidate): null|false|SolvingTimePrediction
    {
        [$v12, $v7] = [$ownRecord?->result, $candidate?->result];

        if ($ownRecord === null || $v12 === null || $v7 === null || $v12->isPersonalized === false || $v7->isPersonalized === false) {
            return null;
        }

        try {
            $usualChange = Savepoint::run($this->connection, 'usual_change_prediction', fn (): null|TimePredictionResult => $this->getPlayerUsualChange->ofSolve(
                $time->tracker()->id->toString(),
                $time->puzzle->id->toString(),
                $v12,
                $v7->predictedSeconds,
                SolveMoment::of($time->finishedAt, $time->trackedAt),
                $time->id->toString(),
            ));

            return $usualChange !== null ? SolvingTimePrediction::predicted($usualChange, $ownRecord->source, CandidatePredictionCalculator::USUAL_CHANGE_VERSION) : null;
        } catch (Throwable $e) {
            $this->logger->warning('Could not compute the v13 prediction of an added solving time - left for the backfill', [
                'timeId' => $time->id->toString(),
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * Call after an edit: when the edit made the prediction obsolete (or it was never evaluated),
     * the time is reconstructed in the background - named explicitly, because a reconstruction
     * that was already running for this player may write a prediction for the old data first.
     */
    public function reconstructIfPending(PuzzleSolvingTime $time): void
    {
        if ($time->isPredictionPending()) {
            $this->scheduleReconstruction($time, invalidatedAt: $this->clock->now());
        }
    }

    /**
     * Solved on the tracking day or the day before (finished_at is a date), or no date given.
     */
    public static function isSolvedRecently(PuzzleSolvingTime $time): bool
    {
        if ($time->finishedAt === null) {
            return true;
        }

        return $time->finishedAt >= $time->trackedAt->setTime(0, 0)->modify('-1 day');
    }

    /**
     * @param null|DateTimeImmutable $invalidatedAt an edit forgot the prediction then: the time is named
     */
    private function scheduleReconstruction(PuzzleSolvingTime $time, null|DateTimeImmutable $invalidatedAt = null): void
    {
        // After the current bus: the time must be committed before the worker looks for it.
        // Async explicitly - the backfill command dispatches the same message synchronously
        $this->messageBus->dispatch(
            new BackfillSolvingTimePredictions(
                $time->tracker()->id->toString(),
                $invalidatedAt !== null ? [$time->id->toString()] : [],
                invalidatedAt: $invalidatedAt,
            ),
            [new DispatchAfterCurrentBusStamp(), new TransportNamesStamp(['async'])],
        );
    }
}
