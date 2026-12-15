<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\SolvingTimePredictionRecord;
use SpeedPuzzling\Web\Message\BackfillSolvingTimePredictions;
use SpeedPuzzling\Web\Query\GetTimesAwaitingImagePredictions;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\SolvingTimePredictionRecordRepository;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionReconstructor;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\ReconstructionScopeProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Value\PredictionsSideBySide;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\SolvingTimePrediction;
use SpeedPuzzling\Web\Value\TimePredictionMethod;
use SpeedPuzzling\Web\Value\TimePredictionSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class BackfillSolvingTimePredictionsHandler
{
    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private PredictionReconstructor $predictionReconstructor,
        private SolvingTimePredictionRecordRepository $recordRepository,
        private ClockInterface $clock,
        // PREDICTION_CANDIDATE_ROWS / PREDICTION_SHOWN_MODEL and the fits - shared with the back-dated add and the recap
        private ReconstructionScopeProvider $scopeProvider,
        private GetTimesAwaitingImagePredictions $getTimesAwaitingImagePredictions,
    ) {
    }

    /**
     * The shown prediction (puzzle_solving_time) is written only for pending and re-evaluated times (an edit that changed
     * what it depends on): once written it is never rewritten - not by a new fit, a new model or a switch of the shown
     * model (Jan, 2026-12-09: "the prediction should always be exactly the same no matter who is looking at it and
     * when"; prediction-history.md "A shown prediction is frozen"). The side-by-side
     * row of the current model is written wherever it is missing, and replaced when the time was re-evaluated (or,
     * asked for, when it is a reconstruction from before the current fit).
     *
     * The image / blend rows of a first try (Insights plan §5.4) follow the same rules, from the puzzle's out-of-fold
     * estimate only (PredictionReconstructor): written once the puzzle has one, a live row written without an estimate
     * replaced by the reconstruction, a re-evaluated time that is no first try any more (or has no out-of-fold estimate
     * now) loses its rows; with recomputeImage also reconstructions older than the estimate. A time the work list names
     * as a first try that reconstructs as a repeat (its stored statistical row is older than a merge or a back-dated
     * earlier solve) gets reconstructed "not predictable" rows without an estimate - done, never listed again.
     *
     * The candidate model's (v4, never shown) row of every solo time once it is fitted and its rows are switched on
     * (PREDICTION_CANDIDATE_ROWS, or the message asks): written where missing, replaced
     * when the time was re-evaluated or, asked for, when it is a reconstruction from before the candidate's fit.
     *
     * Before the model's first fit (prediction_model_fit) no side-by-side rows at all: they would hold the defaults'
     * predictions without priors under the current model version, as if fitted - the shown prediction of a pending
     * time is still written (and kept).
     *
     * @return int how many times got something written (shown or side by side)
     */
    public function __invoke(BackfillSolvingTimePredictions $message): int
    {
        $scope = $this->scopeProvider->current($message->candidateRows);
        $fittedAt = $scope->fittedAt;
        $fitted = $scope->isFitted();
        // The candidate model: its rows once it is fitted, with the statistical model's - always while it is the shown one
        $candidateFittedAt = $scope->candidateFittedAt;
        $recomputeCandidateBefore = $message->recomputeReconstructed ? $candidateFittedAt : null;
        // Only side-by-side reconstructions from before the current fit: a run that stopped continues where it was
        $recomputeBefore = $message->recomputeReconstructed ? $fittedAt : null;
        $imageTimeIds = $fitted ? $this->getTimesAwaitingImagePredictions->ofPlayer($message->playerId, $message->recomputeImage) : [];

        // Locked before anything is read, so the reconstruction sees every edit committed before it
        $times = $this->puzzleSolvingTimeRepository->findForPredictionOfPlayer(
            $message->playerId,
            $message->reevaluateTimeIds,
            $recomputeBefore,
            withSideRows: $fitted,
            imageTimeIds: $imageTimeIds,
            withCandidateRows: $candidateFittedAt !== null,
            recomputeCandidateBefore: $recomputeCandidateBefore,
            withSkillRepeatRows: $scope->skillRepeats,
            withCorrectedRepeatRows: $scope->correctedRepeats,
            withPlayerCorrectedRepeatRows: $scope->playerCorrectedRepeats,
            withRefinedRepeatRows: $scope->refinedRepeats,
        );

        if ($times === []) {
            return 0;
        }

        $timeIds = array_map(static fn (PuzzleSolvingTime $time): string => $time->id->toString(), $times);
        $predictions = $this->predictionReconstructor->reconstructSideBySide($message->playerId, $timeIds, withCandidate: $candidateFittedAt !== null);
        $records = $fitted
            ? $this->recordRepository->forTimesByPredictor($timeIds, [PredictorKind::Statistical, PredictorKind::Image, PredictorKind::Blend], TimePredictionCalculator::MODEL_VERSION)
            : [];
        $candidateRecords = $candidateFittedAt !== null
            ? $this->recordRepository->forTimesByPredictor($timeIds, [PredictorKind::Candidate], CandidatePredictionCalculator::MODEL_VERSION)[PredictorKind::Candidate->value] ?? []
            : [];
        $skillRecords = $scope->skillRepeats
            ? $this->recordRepository->forTimesByPredictor($timeIds, [PredictorKind::Candidate], CandidatePredictionCalculator::REPEAT_SKILL_VERSION)[PredictorKind::Candidate->value] ?? []
            : [];
        $correctedRecords = $scope->correctedRepeats
            ? $this->recordRepository->forTimesByPredictor($timeIds, [PredictorKind::Candidate], CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION)[PredictorKind::Candidate->value] ?? []
            : [];
        $playerCorrectedRecords = $scope->playerCorrectedRepeats
            ? $this->recordRepository->forTimesByPredictor($timeIds, [PredictorKind::Candidate], CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION)[PredictorKind::Candidate->value] ?? []
            : [];
        $refinedRecords = $scope->refinedRepeats
            ? $this->recordRepository->forTimesByPredictor($timeIds, [PredictorKind::Candidate], CandidatePredictionCalculator::REFINED_REPEAT_VERSION)[PredictorKind::Candidate->value] ?? []
            : [];
        $reevaluate = array_flip($message->reevaluateTimeIds);
        $awaitingImage = array_flip($imageTimeIds);

        $now = $this->clock->now();
        $recorded = 0;

        foreach ($times as $time) {
            $timeId = $time->id->toString();
            $sideBySide = $predictions[$timeId] ?? null;

            if ($sideBySide === null) {
                continue;
            }

            $prediction = $sideBySide->statistical;
            $reevaluated = $time->isPredictionPending() || (isset($reevaluate[$timeId]) && self::predictedBefore($time, $message->invalidatedAt));
            $written = false;

            // The shown one, only where there is none (pending) or an edit invalidated it and a reconstruction of the old
            // data wrote it meanwhile - never over a stored one. None while the shown candidate failed (shown() = null):
            // the time stays pending, the next backfill comes back
            $shown = $reevaluated ? $sideBySide->shown($scope->shown) : null;

            if ($shown !== null) {
                $time->recordPrediction($shown, $now);
                $written = true;
            }

            if ($fitted) {
                $record = $records[PredictorKind::Statistical->value][$timeId] ?? null;

                if ($record === null) {
                    $this->recordRepository->save(new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Statistical, TimePredictionCalculator::MODEL_VERSION, $prediction, $now));
                    $written = true;
                } elseif ($reevaluated || self::isReconstructionBefore($record->source, $record->computedAt, $recomputeBefore)) {
                    $record->record($prediction, $now);
                    $written = true;
                }

                $written = $this->recordImageRows($time, $sideBySide, $records, $reevaluated, isset($awaitingImage[$timeId]), $recomputeBefore, $now) || $written;
            }

            // The candidate's row: written where missing, replaced like the statistical one (re-evaluated, or a
            // reconstruction from before the candidate's fit when recomputing)
            if ($candidateFittedAt !== null && $sideBySide->candidate !== null) {
                $record = $candidateRecords[$timeId] ?? null;
                $estimate = $sideBySide->firstTry ? $sideBySide->imageEstimate : null;

                if ($record === null) {
                    $candidateRecords[$timeId] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::MODEL_VERSION, $sideBySide->candidate, $now, $estimate);
                    $this->recordRepository->save($candidateRecords[$timeId]);
                    $written = true;
                } elseif ($reevaluated || self::isReconstructionBefore($record->source, $record->computedAt, $recomputeCandidateBefore)) {
                    $record->record($sideBySide->candidate, $now, $estimate);
                    $written = true;
                }
            }

            // A repeat's v8 row, the same way (v8's first try is v7's - no row of its own)
            if ($scope->skillRepeats) {
                $record = $skillRecords[$timeId] ?? null;

                if ($sideBySide->skillRepeat !== null) {
                    if ($record === null) {
                        $this->recordRepository->save(new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::REPEAT_SKILL_VERSION, $sideBySide->skillRepeat, $now));
                        $written = true;
                    } elseif ($reevaluated || self::isReconstructionBefore($record->source, $record->computedAt, $recomputeCandidateBefore)) {
                        $record->record($sideBySide->skillRepeat, $now);
                        $written = true;
                    }
                } elseif ($record === null ? ($candidateRecords[$timeId] ?? null)?->method === TimePredictionMethod::Personal : ($reevaluated || self::isReconstructionBefore($record->source, $record->computedAt, $recomputeCandidateBefore))) {
                    // No v8 now, yet listed for it: v7's repeat row (personal) without a v8 one, but the time no longer
                    // reconstructs as a repeat (its earlier solve was removed or flagged) - or an edit / a recompute made
                    // the v8 row there obsolete. A reconstructed "not predictable" v8 row closes it, or the work list
                    // (findForPredictionOfPlayer(), GetPlayersWithPendingPredictions) would name it on every run
                    $closed = SolvingTimePrediction::notPredictable(TimePredictionSource::Reconstructed, CandidatePredictionCalculator::REPEAT_SKILL_VERSION);

                    if ($record === null) {
                        $this->recordRepository->save(new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::REPEAT_SKILL_VERSION, $closed, $now));
                    } else {
                        $record->record($closed, $now);
                    }

                    $written = true;
                }
            }

            // A repeat's v9 row, the same way as v8's - closed by a "not predictable" row when the time has none now
            if ($scope->correctedRepeats) {
                $record = $correctedRecords[$timeId] ?? null;

                if ($sideBySide->correctedRepeat !== null) {
                    if ($record === null) {
                        $this->recordRepository->save(new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION, $sideBySide->correctedRepeat, $now));
                        $written = true;
                    } elseif ($reevaluated || self::isReconstructionBefore($record->source, $record->computedAt, $recomputeCandidateBefore)) {
                        $record->record($sideBySide->correctedRepeat, $now);
                        $written = true;
                    }
                } elseif ($record === null ? ($candidateRecords[$timeId] ?? null)?->method === TimePredictionMethod::Personal : ($reevaluated || self::isReconstructionBefore($record->source, $record->computedAt, $recomputeCandidateBefore))) {
                    $closed = SolvingTimePrediction::notPredictable(TimePredictionSource::Reconstructed, CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION);

                    if ($record === null) {
                        $this->recordRepository->save(new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION, $closed, $now));
                    } else {
                        $record->record($closed, $now);
                    }

                    $written = true;
                }
            }

            // ... and its v10 row the same way
            if ($scope->playerCorrectedRepeats) {
                $record = $playerCorrectedRecords[$timeId] ?? null;

                if ($sideBySide->playerCorrectedRepeat !== null) {
                    if ($record === null) {
                        $this->recordRepository->save(new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION, $sideBySide->playerCorrectedRepeat, $now));
                        $written = true;
                    } elseif ($reevaluated || self::isReconstructionBefore($record->source, $record->computedAt, $recomputeCandidateBefore)) {
                        $record->record($sideBySide->playerCorrectedRepeat, $now);
                        $written = true;
                    }
                } elseif ($sideBySide->playerCorrectedRepeatFailed) {
                    // Failed, not "none": never closed, the next run lists it again (a run takes each player once). A row an
                    // edit made obsolete goes, or it would stay as if it were current
                    if ($reevaluated && $record !== null) {
                        $this->recordRepository->delete($record);
                        $written = true;
                    }
                } elseif ($record === null ? ($candidateRecords[$timeId] ?? null)?->method === TimePredictionMethod::Personal : ($reevaluated || self::isReconstructionBefore($record->source, $record->computedAt, $recomputeCandidateBefore))) {
                    $closed = SolvingTimePrediction::notPredictable(TimePredictionSource::Reconstructed, CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION);

                    if ($record === null) {
                        $this->recordRepository->save(new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION, $closed, $now));
                    } else {
                        $record->record($closed, $now);
                    }

                    $written = true;
                }
            }

            // ... and its v11 row the same way
            if ($scope->refinedRepeats) {
                $record = $refinedRecords[$timeId] ?? null;

                if ($sideBySide->refinedRepeat !== null) {
                    if ($record === null) {
                        $this->recordRepository->save(new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::REFINED_REPEAT_VERSION, $sideBySide->refinedRepeat, $now));
                        $written = true;
                    } elseif ($reevaluated || self::isReconstructionBefore($record->source, $record->computedAt, $recomputeCandidateBefore)) {
                        $record->record($sideBySide->refinedRepeat, $now);
                        $written = true;
                    }
                } elseif ($sideBySide->refinedRepeatFailed) {
                    // Failed, not "none": never closed, the next run lists it again (a run takes each player once). A row an
                    // edit made obsolete goes, or it would stay as if it were current
                    if ($reevaluated && $record !== null) {
                        $this->recordRepository->delete($record);
                        $written = true;
                    }
                } elseif ($record === null ? ($candidateRecords[$timeId] ?? null)?->method === TimePredictionMethod::Personal : ($reevaluated || self::isReconstructionBefore($record->source, $record->computedAt, $recomputeCandidateBefore))) {
                    $closed = SolvingTimePrediction::notPredictable(TimePredictionSource::Reconstructed, CandidatePredictionCalculator::REFINED_REPEAT_VERSION);

                    if ($record === null) {
                        $this->recordRepository->save(new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::REFINED_REPEAT_VERSION, $closed, $now));
                    } else {
                        $record->record($closed, $now);
                    }

                    $written = true;
                }
            }

            if ($written) {
                $recorded++;
            }
        }

        return $recorded;
    }

    /**
     * @param array<string, array<string, SolvingTimePredictionRecord>> $records predictor => time id => row
     * @param bool $reevaluated pending or named (an edit)
     * @param bool $awaiting listed by GetTimesAwaitingImagePredictions (missing, written live without an estimate, stale)
     * @return bool whether a row was written or removed
     */
    private function recordImageRows(
        PuzzleSolvingTime $time,
        PredictionsSideBySide $sideBySide,
        array $records,
        bool $reevaluated,
        bool $awaiting,
        null|DateTimeImmutable $recomputeBefore,
        DateTimeImmutable $now,
    ): bool {
        $timeId = $time->id->toString();
        $written = false;
        $rows = [
            [PredictorKind::Image, $sideBySide->image],
            [PredictorKind::Blend, $sideBySide->blend],
        ];

        foreach ($rows as [$predictor, $prediction]) {
            $record = $records[$predictor->value][$timeId] ?? null;

            if ($prediction === null) {
                if ($awaiting) {
                    // Listed as a first try (its stored statistical row says so) but it reconstructs as a repeat now -
                    // a merge or an earlier solve back-dated in front of it (docs/TODO.md): a reconstructed "not
                    // predictable" row without an estimate closes it, or the work list would name it on every run
                    $closed = SolvingTimePrediction::notPredictable(TimePredictionSource::Reconstructed);

                    if ($record === null) {
                        $this->recordRepository->save(new SolvingTimePredictionRecord(Uuid::uuid7(), $time, $predictor, TimePredictionCalculator::MODEL_VERSION, $closed, $now));
                    } else {
                        $record->record($closed, $now);
                    }

                    $written = true;
                } elseif ($record !== null && $reevaluated) {
                    // No image prediction for this time now (a repeat, or no out-of-fold estimate): an edit made what
                    // was there obsolete; otherwise the row stays (a live one is history)
                    $this->recordRepository->delete($record);
                    $written = true;
                }

                continue;
            }

            if ($record === null) {
                $this->recordRepository->save(new SolvingTimePredictionRecord(Uuid::uuid7(), $time, $predictor, TimePredictionCalculator::MODEL_VERSION, $prediction, $now, $sideBySide->imageEstimate));
                $written = true;
            } elseif ($reevaluated || $awaiting || self::isReconstructionBefore($record->source, $record->computedAt, $recomputeBefore)) {
                $record->record($prediction, $now, $sideBySide->imageEstimate);
                $written = true;
            }
        }

        return $written;
    }

    private static function isReconstructionBefore(null|TimePredictionSource $source, null|DateTimeImmutable $computedAt, null|DateTimeImmutable $fittedAt): bool
    {
        return $fittedAt !== null
            && $source === TimePredictionSource::Reconstructed
            && $computedAt !== null
            && $computedAt <= $fittedAt;
    }

    /**
     * A named time whose stored prediction was computed at or before the edit that named it: a reconstruction that read
     * the data before the edit (prediction_computed_at is its start) and wrote after forgetPrediction() - replaced. One
     * computed after the edit stays (frozen). The same second counts as before: the column keeps seconds only.
     */
    private static function predictedBefore(PuzzleSolvingTime $time, null|DateTimeImmutable $invalidatedAt): bool
    {
        return $invalidatedAt !== null
            && $time->predictionComputedAt !== null
            && $time->predictionComputedAt->getTimestamp() <= $invalidatedAt->getTimestamp();
    }
}
