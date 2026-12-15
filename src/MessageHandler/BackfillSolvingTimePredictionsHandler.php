<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\SolvingTimePredictionRecord;
use SpeedPuzzling\Web\Message\BackfillSolvingTimePredictions;
use SpeedPuzzling\Web\Query\GetTimesAwaitingImagePredictions;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\SolvingTimePredictionRecordRepository;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecordReconstructor;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelParametersProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionReconstructor;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\ReconstructionScopeProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChangeReconstructor;
use SpeedPuzzling\Web\Services\Savepoint;
use SpeedPuzzling\Web\Value\PredictionsSideBySide;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\SolvingTimePrediction;
use SpeedPuzzling\Web\Value\TimePredictionMethod;
use SpeedPuzzling\Web\Value\TimePredictionSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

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
        private OwnRecordReconstructor $ownRecordReconstructor,
        private UsualChangeReconstructor $usualChangeReconstructor,
        private PredictionModelParametersProvider $parametersProvider,
        private Connection $connection,
        private LoggerInterface $logger,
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
        // v12's rows from before its own fit or the one it is built on
        $recomputeOwnRecordBefore = $recomputeCandidateBefore !== null && $scope->ownRecordFittedAt !== null ? max($recomputeCandidateBefore, $scope->ownRecordFittedAt) : null;
        // v13's rows from before its own fit or v12's
        $recomputeUsualChangeBefore = $recomputeOwnRecordBefore !== null && $scope->usualChangeFittedAt !== null ? max($recomputeOwnRecordBefore, $scope->usualChangeFittedAt) : null;
        // Only side-by-side reconstructions from before the current fit: a run that stopped continues where it was
        $recomputeBefore = $message->recomputeReconstructed ? $fittedAt : null;
        $imageTimeIds = $fitted ? $this->getTimesAwaitingImagePredictions->ofPlayer($message->playerId, $message->recomputeImage) : [];

        // Locked before anything is read, so the reconstruction sees every edit committed before it
        $find = fn (bool $withOwnRows): array => $this->puzzleSolvingTimeRepository->findForPredictionOfPlayer(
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
            withOwnRecordRows: $withOwnRows && $scope->withOwnRecord(),
            recomputeOwnRecordBefore: $recomputeOwnRecordBefore,
            withUsualChangeRows: $withOwnRows && $scope->withUsualChange(),
            recomputeUsualChangeBefore: $recomputeUsualChangeBefore,
        );
        $times = $find($scope->withOwnRecord());

        if ($times === []) {
            return 0;
        }

        $timeIds = array_map(static fn (PuzzleSolvingTime $time): string => $time->id->toString(), $times);
        // A time listed for its v12 or v13 row only rests on the rows it has: nothing else is reconstructed for it - their first
        // fill is every boxed time / repeat there is
        $reconstructedIds = $scope->withOwnRecord() ? array_map(static fn (PuzzleSolvingTime $time): string => $time->id->toString(), $find(false)) : $timeIds;
        $predictions = $reconstructedIds !== [] ? $this->predictionReconstructor->reconstructSideBySide($message->playerId, $reconstructedIds, withCandidate: $candidateFittedAt !== null) : [];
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
        $ownRecords = $scope->withOwnRecord()
            ? $this->recordRepository->forTimesByPredictor($timeIds, [PredictorKind::Candidate], CandidatePredictionCalculator::OWN_RECORD_VERSION)[PredictorKind::Candidate->value] ?? []
            : [];
        $usualChangeRecords = $scope->withUsualChange()
            ? $this->recordRepository->forTimesByPredictor($timeIds, [PredictorKind::Candidate], CandidatePredictionCalculator::USUAL_CHANGE_VERSION)[PredictorKind::Candidate->value] ?? []
            : [];
        $reevaluate = array_flip($message->reevaluateTimeIds);
        $awaitingImage = array_flip($imageTimeIds);
        $ownRecordBases = [];
        $ownRecordResults = [];
        $usualChangeBases = [];
        $usualChangeResults = [];
        $reconstructed = array_flip($reconstructedIds);

        // v12 last: on the base rows as they are once this run has written them - the same numbers as a run that finds them stored
        if ($scope->withOwnRecord()) {
            foreach ($times as $time) {
                $timeId = $time->id->toString();

                // Asked for and not reconstructed (the player's solve is gone meanwhile): nothing is written for it
                if (isset($predictions[$timeId]) || isset($reconstructed[$timeId]) === false) {
                    $ownRecordBases[$timeId] = self::ownRecordBaseAfter($predictions[$timeId] ?? null, $candidateRecords[$timeId] ?? null, $refinedRecords[$timeId] ?? null, self::isReevaluated($time, $reevaluate, $message->invalidatedAt), $recomputeCandidateBefore);
                }
            }

            $ownRecordResults = $this->ownRecords($message->playerId, $ownRecordBases);

            foreach ($predictions as $timeId => $sideBySide) {
                $predictions[$timeId] = $sideBySide->withOwnRecord($ownRecordResults[$timeId] ?? null, TimePredictionSource::Reconstructed);
            }
        }

        // v13 after it, the same way: on v12's and v7's repeats as they are once this run has written them
        if ($scope->withUsualChange()) {
            foreach ($times as $time) {
                $timeId = $time->id->toString();

                if (array_key_exists($timeId, $ownRecordBases)) {
                    $usualChangeBases[$timeId] = self::usualChangeBaseAfter($predictions[$timeId] ?? null, $candidateRecords[$timeId] ?? null, $ownRecordResults[$timeId] ?? null, $ownRecords[$timeId] ?? null, self::isReevaluated($time, $reevaluate, $message->invalidatedAt), $recomputeCandidateBefore, $recomputeOwnRecordBefore);
                }
            }

            $usualChangeResults = $this->usualChanges($message->playerId, array_filter($usualChangeBases, is_array(...)));

            foreach ($usualChangeBases as $timeId => $base) {
                // Nothing to move because v12 failed is v13's failure too
                if ($base === false) {
                    $usualChangeResults[$timeId] = false;
                }

                if (isset($predictions[$timeId])) {
                    $predictions[$timeId] = $predictions[$timeId]->withUsualChange($usualChangeResults[$timeId] ?? null, TimePredictionSource::Reconstructed);
                }
            }
        }

        $now = $this->clock->now();
        $recorded = 0;

        foreach ($times as $time) {
            $timeId = $time->id->toString();
            $sideBySide = $predictions[$timeId] ?? null;

            if ($sideBySide === null) {
                // Listed for its v12 or v13 row only
                $ownRecordWritten = array_key_exists($timeId, $ownRecordBases) && $this->recordOwnRecord($time, $ownRecordResults[$timeId] ?? null, $ownRecords[$timeId] ?? null, $ownRecordBases[$timeId], false, $recomputeOwnRecordBefore, $now);
                $usualChangeWritten = array_key_exists($timeId, $usualChangeBases) && $this->recordUsualChange($time, $usualChangeResults[$timeId] ?? null, $usualChangeRecords[$timeId] ?? null, $usualChangeBases[$timeId], false, $recomputeUsualChangeBefore, $now);

                if ($ownRecordWritten || $usualChangeWritten) {
                    $recorded++;
                }

                continue;
            }

            $prediction = $sideBySide->statistical;
            $reevaluated = self::isReevaluated($time, $reevaluate, $message->invalidatedAt);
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

            // ... and the v12 row of either kind, on what the rows above say now
            if ($scope->withOwnRecord()) {
                $written = $this->recordOwnRecord($time, $ownRecordResults[$timeId] ?? null, $ownRecords[$timeId] ?? null, $ownRecordBases[$timeId] ?? null, $reevaluated, $recomputeOwnRecordBefore, $now) || $written;
            }

            // ... and a repeat's v13 row on that
            if ($scope->withUsualChange()) {
                $written = $this->recordUsualChange($time, $usualChangeResults[$timeId] ?? null, $usualChangeRecords[$timeId] ?? null, $usualChangeBases[$timeId] ?? null, $reevaluated, $recomputeUsualChangeBefore, $now) || $written;
            }

            if ($written) {
                $recorded++;
            }
        }

        return $recorded;
    }

    /**
     * v12's predictions of the player's times (OwnRecordReconstructor) on their base rows as they are once this run is over;
     * false = it failed (logged) - v12 alone is then tried again by the next run.
     *
     * @param array<string, null|TimePredictionResult> $bases
     * @return array<string, null|false|TimePredictionResult>
     */
    private function ownRecords(string $playerId, array $bases): array
    {
        try {
            return Savepoint::run($this->connection, 'own_record_backfill', function () use ($playerId, $bases): array {
                $model = $this->parametersProvider->ownRecord();

                // The scope says v12 is fitted: no readable model now is a failure, never "v12 has nothing for these times"
                // (that would close their rows as "not predictable" for good)
                if ($model === null) {
                    throw new RuntimeException('The v12 fit is stored but cannot be read');
                }

                return $this->ownRecordReconstructor->reconstruct($playerId, $bases, $model);
            });
        } catch (Throwable $e) {
            $this->logger->warning('Could not reconstruct the v12 predictions of a player - left for the next backfill', [
                'playerId' => $playerId,
                'exception' => $e,
            ]);

            return array_fill_keys(array_keys($bases), false);
        }
    }

    /**
     * v13's predictions of the player's repeats (UsualChangeReconstructor) on v12's and v7's rows as they are once this run is
     * over; false = it failed (logged) - v13 alone is then tried again by the next run.
     *
     * @param array<string, array{0: null|TimePredictionResult, 1: null|int}> $bases
     * @return array<string, null|false|TimePredictionResult>
     */
    private function usualChanges(string $playerId, array $bases): array
    {
        try {
            return Savepoint::run($this->connection, 'usual_change_backfill', function () use ($playerId, $bases): array {
                // Fitted (the scope says so) but unreadable is a failure, never "v13 has nothing for these times"
                $model = $this->parametersProvider->usualChange() ?? throw new RuntimeException('The v13 fit is stored but cannot be read');

                return $this->usualChangeReconstructor->reconstruct($playerId, $bases, $model);
            });
        } catch (Throwable $e) {
            $this->logger->warning('Could not reconstruct the v13 predictions of a player - left for the next backfill', [
                'playerId' => $playerId,
                'exception' => $e,
            ]);

            return array_fill_keys(array_keys($bases), false);
        }
    }

    /**
     * What v13 is built on once this run has written its rows: v12's repeat and v7's in seconds (the conditions of the writes
     * above); null each = no repeat. False = v12 failed and has no row that stays.
     *
     * @return false|array{0: null|TimePredictionResult, 1: null|int}
     */
    private static function usualChangeBaseAfter(null|PredictionsSideBySide $sideBySide, null|SolvingTimePredictionRecord $candidate, null|false|TimePredictionResult $ownRecord, null|SolvingTimePredictionRecord $ownRecordRow, bool $reevaluated, null|DateTimeImmutable $recomputeCandidateBefore, null|DateTimeImmutable $recomputeOwnRecordBefore): false|array
    {
        $isReplaced = static fn (null|SolvingTimePredictionRecord $record, null|DateTimeImmutable $before): bool => $record === null || $reevaluated || self::isReconstructionBefore($record->source, $record->computedAt, $before);

        if ($ownRecord === false && ($ownRecordRow === null || $reevaluated)) {
            return false;
        }

        $v12 = $ownRecord !== false && $isReplaced($ownRecordRow, $recomputeOwnRecordBefore) ? $ownRecord : $ownRecordRow?->result();
        $v7 = $sideBySide?->candidate !== null && $isReplaced($candidate, $recomputeCandidateBefore) ? $sideBySide->candidate->result : $candidate?->result();

        return [$v12?->isPersonalized === true ? $v12 : null, $v7?->isPersonalized === true ? $v7->predictedSeconds : null];
    }

    /**
     * What v12 is built on once this run has written its rows: the time's v11 repeat, else v7's first try - the row that
     * stays, or the one that replaces it (the conditions of the writes above). Nothing reconstructed = the rows that are there.
     */
    private static function ownRecordBaseAfter(null|PredictionsSideBySide $sideBySide, null|SolvingTimePredictionRecord $candidate, null|SolvingTimePredictionRecord $refined, bool $reevaluated, null|DateTimeImmutable $recomputeBefore): null|TimePredictionResult
    {
        if ($sideBySide === null) {
            $firstTry = $candidate?->result();

            return $refined?->result() ?? ($firstTry?->isPersonalized === false ? $firstTry : null);
        }

        $isReplaced = static fn (null|SolvingTimePredictionRecord $record): bool => $record === null || $reevaluated || self::isReconstructionBefore($record->source, $record->computedAt, $recomputeBefore);

        $repeat = match (true) {
            // Failed: nothing is written over the row, an obsolete one goes
            $sideBySide->refinedRepeatFailed => $reevaluated ? null : $refined?->result(),
            $isReplaced($refined) => $sideBySide->refinedRepeat?->result,
            default => $refined?->result(),
        };

        if ($repeat !== null) {
            return $repeat;
        }

        $firstTry = $sideBySide->candidate !== null && $isReplaced($candidate) ? $sideBySide->candidate->result : $candidate?->result();

        return $firstTry?->isPersonalized === false ? $firstTry : null;
    }

    /**
     * The v12 row: written where missing, replaced like the rows it is built on, closed by a "not predictable" one where
     * the work list would name the time again although v12 has nothing for it.
     */
    private function recordOwnRecord(PuzzleSolvingTime $time, null|false|TimePredictionResult $ownRecord, null|SolvingTimePredictionRecord $record, null|TimePredictionResult $base, bool $reevaluated, null|DateTimeImmutable $recomputeBefore, DateTimeImmutable $now): bool
    {
        // Failed, not "none": never closed
        if ($ownRecord === false) {
            if ($reevaluated && $record !== null) {
                $this->recordRepository->delete($record);

                return true;
            }

            return false;
        }

        $isReplaced = $record !== null && ($reevaluated || self::isReconstructionBefore($record->source, $record->computedAt, $recomputeBefore));

        if ($record !== null && $isReplaced === false) {
            return false;
        }

        // Nothing to build it on (an unboxed solve, "not predictable") and no row: the list does not name it
        if ($record === null && $ownRecord === null && ($base === null || $time->unboxed)) {
            return false;
        }

        $prediction = $ownRecord !== null
            ? SolvingTimePrediction::predicted($ownRecord, TimePredictionSource::Reconstructed, CandidatePredictionCalculator::OWN_RECORD_VERSION)
            : SolvingTimePrediction::notPredictable(TimePredictionSource::Reconstructed, CandidatePredictionCalculator::OWN_RECORD_VERSION);

        if ($record === null) {
            $this->recordRepository->save(new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::OWN_RECORD_VERSION, $prediction, $now));
        } else {
            $record->record($prediction, $now);
        }

        return true;
    }

    /**
     * The v13 row, like v12's (recordOwnRecord()): written where missing, replaced with the rows it is built on, closed by a "not
     * predictable" one where the work list would name the time again although v13 has nothing for it.
     *
     * @param null|false|array{0: null|TimePredictionResult, 1: null|int} $base
     */
    private function recordUsualChange(PuzzleSolvingTime $time, null|false|TimePredictionResult $usualChange, null|SolvingTimePredictionRecord $record, null|false|array $base, bool $reevaluated, null|DateTimeImmutable $recomputeBefore, DateTimeImmutable $now): bool
    {
        // Failed, not "none": never closed
        if ($usualChange === false) {
            if ($reevaluated && $record !== null) {
                $this->recordRepository->delete($record);

                return true;
            }

            return false;
        }

        if ($record !== null && $reevaluated === false && self::isReconstructionBefore($record->source, $record->computedAt, $recomputeBefore) === false) {
            return false;
        }

        // No repeat of v12 and v7, or an unboxed solve, and no row: the list does not name it
        $isListed = is_array($base) && $base[0] !== null && $base[1] !== null && $time->unboxed === false;

        if ($record === null && $usualChange === null && $isListed === false) {
            return false;
        }

        $prediction = $usualChange !== null
            ? SolvingTimePrediction::predicted($usualChange, TimePredictionSource::Reconstructed, CandidatePredictionCalculator::USUAL_CHANGE_VERSION)
            : SolvingTimePrediction::notPredictable(TimePredictionSource::Reconstructed, CandidatePredictionCalculator::USUAL_CHANGE_VERSION);

        if ($record === null) {
            $this->recordRepository->save(new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::USUAL_CHANGE_VERSION, $prediction, $now));
        } else {
            $record->record($prediction, $now);
        }

        return true;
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
     * @param array<string, int> $named
     */
    private static function isReevaluated(PuzzleSolvingTime $time, array $named, null|DateTimeImmutable $invalidatedAt): bool
    {
        return $time->isPredictionPending() || (isset($named[$time->id->toString()]) && self::predictedBefore($time, $invalidatedAt));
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
