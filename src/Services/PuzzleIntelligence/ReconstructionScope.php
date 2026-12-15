<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\SolvingTimePredictionRecord;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Value\PredictionsSideBySide;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\ShownPredictionModel;

/**
 * What a reconstruction makes and keeps (docs/features/puzzle-intelligence/prediction-history.md): which model's
 * prediction is the shown one, whether the side-by-side rows of the statistical model (its fit) and of the candidate
 * (its fit, its rows switched on or shown) are written. One answer for the backfill handler, the synchronous
 * reconstruction of a back-dated add (SolvingTimePredictor) and the recap's read-time fallback
 * (GetSolvingTimePrediction) - so the three store and show the same prediction. ReconstructionScopeProvider builds it.
 */
readonly final class ReconstructionScope
{
    public function __construct(
        // The statistical model's fit - null = never fitted: no side-by-side rows at all
        public null|DateTimeImmutable $fittedAt,
        // The candidate's fit when its predictions are made (fitted, and its rows on, asked for or shown) - else null
        public null|DateTimeImmutable $candidateFittedAt,
        public ShownPredictionModel $shown,
        // The candidate's fit carries the v8 repeat model: v8 repeat rows are written next to v7's
        public bool $skillRepeats = false,
        // ... and v9's correction (RepeatCorrectionModel): v9 repeat rows are written next to v8's
        public bool $correctedRepeats = false,
        // ... and v10's (v9's terms and the player's own): v10 repeat rows are written next to v9's
        public bool $playerCorrectedRepeats = false,
        // ... and v11's refinement of v10's (RepeatRefinementModel): v11 repeat rows are written next to v10's
        public bool $refinedRepeats = false,
        // v12's own fit on top of all that (OwnRecordModel): v12 rows are written next to v7's first tries and v11's repeats;
        // null = none
        public null|DateTimeImmutable $ownRecordFittedAt = null,
        // v13's own fit on top of v12's (UsualChangeModel): v13 rows are written next to v12's repeats; null = none
        public null|DateTimeImmutable $usualChangeFittedAt = null,
    ) {
    }

    public function isFitted(): bool
    {
        return $this->fittedAt !== null;
    }

    public function withCandidate(): bool
    {
        return $this->candidateFittedAt !== null;
    }

    public function withOwnRecord(): bool
    {
        return $this->ownRecordFittedAt !== null;
    }

    public function withUsualChange(): bool
    {
        return $this->usualChangeFittedAt !== null;
    }

    /**
     * The side-by-side rows of a time that has none yet (a back-dated add): exactly what the backfill writes for such a
     * time (BackfillSolvingTimePredictionsHandler, the "row missing" branches) - the statistical model's once fitted, the
     * image / blend ones of a first try with an out-of-fold estimate, the candidate's while it is predicted.
     *
     * @return list<SolvingTimePredictionRecord>
     */
    public function rowsOfNewTime(PuzzleSolvingTime $time, PredictionsSideBySide $sideBySide, DateTimeImmutable $now): array
    {
        $records = [];

        if ($this->isFitted()) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Statistical, TimePredictionCalculator::MODEL_VERSION, $sideBySide->statistical, $now);

            if ($sideBySide->image !== null) {
                $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Image, TimePredictionCalculator::MODEL_VERSION, $sideBySide->image, $now, $sideBySide->imageEstimate);
            }

            if ($sideBySide->blend !== null) {
                $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Blend, TimePredictionCalculator::MODEL_VERSION, $sideBySide->blend, $now, $sideBySide->imageEstimate);
            }
        }

        if ($this->withCandidate() && $sideBySide->candidate !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::MODEL_VERSION, $sideBySide->candidate, $now, $sideBySide->firstTry ? $sideBySide->imageEstimate : null);
        }

        // A repeat's v8 row next to its v7 one (v8's first try is v7's - no row of its own)
        if ($this->withCandidate() && $sideBySide->skillRepeat !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::REPEAT_SKILL_VERSION, $sideBySide->skillRepeat, $now);
        }

        // ... and its v9 row next to it
        if ($this->withCandidate() && $sideBySide->correctedRepeat !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION, $sideBySide->correctedRepeat, $now);
        }

        // ... and its v10 row
        if ($this->withCandidate() && $sideBySide->playerCorrectedRepeat !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION, $sideBySide->playerCorrectedRepeat, $now);
        }

        // ... and its v11 row
        if ($this->withCandidate() && $sideBySide->refinedRepeat !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::REFINED_REPEAT_VERSION, $sideBySide->refinedRepeat, $now);
        }

        // ... and the v12 row of either kind
        if ($this->withCandidate() && $sideBySide->ownRecord !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::OWN_RECORD_VERSION, $sideBySide->ownRecord, $now);
        }

        // ... and a repeat's v13 row
        if ($this->withCandidate() && $sideBySide->usualChange !== null) {
            $records[] = new SolvingTimePredictionRecord(Uuid::uuid7(), $time, PredictorKind::Candidate, CandidatePredictionCalculator::USUAL_CHANGE_VERSION, $sideBySide->usualChange, $now);
        }

        return $records;
    }
}
