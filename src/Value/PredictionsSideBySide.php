<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;

/**
 * What the predictors said about one solve (solving_time_prediction, Insights plan §5.4): the statistical model's
 * prediction (personal for a repeat - the one shown, SolvingTimePrediction::forDisplay()) and, for a first try on a
 * puzzle with a picture estimate, the `image` and `blend` predictors' - null when the puzzle had no usable estimate
 * (none of its current picture, a secret puzzle, or for a reconstruction none out of fold). Repeats have no image
 * predictions: a personal prediction does not use the puzzle's difficulty.
 */
readonly final class PredictionsSideBySide
{
    private function __construct(
        public SolvingTimePrediction $statistical,
        public bool $firstTry,
        public null|ImagePriorInput $imageEstimate = null,
        public null|SolvingTimePrediction $image = null,
        public null|SolvingTimePrediction $blend = null,
        // The candidate model's prediction (version CandidatePredictionCalculator::MODEL_VERSION) - null when the
        // candidate was never fitted (no row then)
        public null|SolvingTimePrediction $candidate = null,
        // A repeat's candidate v8 prediction (skill change and forgetting, CandidatePredictionCalculator::REPEAT_SKILL_VERSION)
        // - null for a first try (v8's first try is v7's) and while the candidate's fit has no v8 repeat model
        public null|SolvingTimePrediction $skillRepeat = null,
        // A repeat's candidate v9 prediction (v8's corrected by explicit terms, CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION)
        // - null for a first try and while the candidate's fit has no v9 correction (or no v8 repeat)
        public null|SolvingTimePrediction $correctedRepeat = null,
        // A repeat's candidate v10 prediction (v8's corrected by v9's terms and the player's own,
        // CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION) - null for a first try and while the candidate's
        // fit has no v10 correction (or no v8 repeat)
        public null|SolvingTimePrediction $playerCorrectedRepeat = null,
        // A repeat's candidate v11 prediction (v10's moved by terms per gap group,
        // CandidatePredictionCalculator::REFINED_REPEAT_VERSION) - null for a first try and while the candidate's fit has no
        // v11 refinement (or no v10 repeat)
        public null|SolvingTimePrediction $refinedRepeat = null,
        // The reconstruction of its v10 / v11 prediction failed (logged) - not "there is none": no row closes it, the next
        // backfill tries again, and while that model is shown the time stays pending (shown()). v11 needs v10's
        public bool $playerCorrectedRepeatFailed = false,
        public bool $refinedRepeatFailed = false,
        // The v12 prediction of either kind (v7's first try, v11's repeat with the player's own record,
        // CandidatePredictionCalculator::OWN_RECORD_VERSION; withOwnRecord()) - null while v12 has no fit, for an unboxed
        // solve and where there is nothing to build it on; $ownRecordFailed like v10's and v11's
        public null|SolvingTimePrediction $ownRecord = null,
        public bool $ownRecordFailed = false,
        // A repeat's v13 prediction (v12's moved by how the player's times usually change,
        // CandidatePredictionCalculator::USUAL_CHANGE_VERSION; withUsualChange()) - null for a first try, while v13 has no fit
        // and where there is no v12; $usualChangeFailed like v12's
        public null|SolvingTimePrediction $usualChange = null,
        public bool $usualChangeFailed = false,
    ) {
    }

    public static function repeat(TimePredictionResult $personal, TimePredictionSource $source, null|TimePredictionResult $candidate = null): self
    {
        return new self(
            SolvingTimePrediction::predicted($personal, $source),
            firstTry: false,
            candidate: $candidate !== null ? SolvingTimePrediction::predicted($candidate, $source, CandidatePredictionCalculator::MODEL_VERSION) : null,
        );
    }

    /**
     * The prediction to store as the shown one (the columns on the time) when the shown model is $shown
     * (ShownPredictionModel::effective()): the candidate's while it is shown, else the statistical model's - without
     * prior-only predictions (SolvingTimePrediction::forDisplay()). The one rule of the backfill, the synchronous
     * reconstruction of a back-dated add and the recap's read-time fallback.
     *
     * Null = nothing to store: the candidate is the shown model (fitted - effective()) but its pass gave nothing. A fitted
     * candidate always answers (a "not predictable" one included), so that is a failure the reconstructor swallowed - the
     * statistical prediction must not be stored in its place: a stored shown prediction is frozen
     * (prediction-history.md), the time stays pending and the backfill comes back.
     */
    public function shown(ShownPredictionModel $shown): null|SolvingTimePrediction
    {
        // v8 (effective only once the candidate's fit has its repeat model - ShownPredictionModel::effective()): a repeat
        // is its v8 prediction, v7's where v8 has none (the add's rule, SolvingTimePredictor - a repeat the reconstruction
        // cannot take as one, a missing personal prediction); none of both = the candidate's pass failed, pending; a
        // first try is v7's
        // v9 the same way one step further: its v9 prediction, else v8's, else v7's; v10: its own, else v9's, v8's, v7's; v11: its own,
        // else v10's and so on
        // The shown repeat model failed: pending like the live add (SolvingTimePredictor), never the model before it - a stored
        // shown prediction is frozen
        if ($this->firstTry === false && (($shown->repeatsAreRefined() && $this->refinedRepeatFailed) || ($shown->repeatsHavePlayerTerms() && $this->playerCorrectedRepeatFailed))) {
            return null;
        }

        // v13: its own repeat, else v12's whole rule; failed = pending
        if ($shown->hasUsualChange() && $this->firstTry === false) {
            if ($this->usualChangeFailed) {
                return null;
            }

            if ($this->usualChange !== null) {
                return $this->usualChange->forDisplay();
            }
        }

        // v12: its own prediction of either kind, else v11's whole rule; failed = pending
        if ($shown->hasOwnRecord() && $this->ownRecordFailed) {
            return null;
        }

        if ($shown->hasOwnRecord() && $this->ownRecord !== null) {
            return $this->ownRecord->forDisplay();
        }

        if ($shown->repeatsAreRefined() && $this->firstTry === false && $this->refinedRepeat !== null) {
            return $this->refinedRepeat->forDisplay();
        }

        if ($shown->repeatsHavePlayerTerms() && $this->firstTry === false) {
            return ($this->playerCorrectedRepeat ?? $this->correctedRepeat ?? $this->skillRepeat ?? $this->candidate)?->forDisplay();
        }

        if ($shown->repeatsAreCorrected() && $this->firstTry === false) {
            return ($this->correctedRepeat ?? $this->skillRepeat ?? $this->candidate)?->forDisplay();
        }

        if ($shown->repeatsAccountForSkill() && $this->firstTry === false) {
            return ($this->skillRepeat ?? $this->candidate)?->forDisplay();
        }

        if ($shown->isCandidate()) {
            return $this->candidate?->forDisplay();
        }

        return $this->statistical->forDisplay();
    }

    /**
     * The same predictions with the candidate's: $fitted = the candidate has a fit (a first try it cannot predict then
     * gets a "not predictable" row of its model version); $skillRepeat = a repeat's v8 prediction (null = none: a first
     * try, or a fit without the v8 repeat model); $correctedRepeat = its v9 prediction (null = none: no v8, or a fit
     * without the v9 correction); $playerCorrectedRepeat = its v10 prediction (null = none: no v8, or a fit without the
     * v10 correction); $refinedRepeat = its v11 prediction (null = none: no v10, or a fit without the v11 refinement); false = v10's / v11's
     * computation failed ($playerCorrectedRepeatFailed / $refinedRepeatFailed).
     */
    public function withCandidate(bool $fitted, null|TimePredictionResult $candidate, TimePredictionSource $source, null|TimePredictionResult $skillRepeat = null, null|TimePredictionResult $correctedRepeat = null, null|false|TimePredictionResult $playerCorrectedRepeat = null, null|false|TimePredictionResult $refinedRepeat = null): self
    {
        if ($fitted === false) {
            return $this;
        }

        return new self(
            $this->statistical,
            $this->firstTry,
            $this->imageEstimate,
            $this->image,
            $this->blend,
            $candidate !== null
                ? SolvingTimePrediction::predicted($candidate, $source, CandidatePredictionCalculator::MODEL_VERSION)
                : SolvingTimePrediction::notPredictable($source, CandidatePredictionCalculator::MODEL_VERSION),
            $skillRepeat !== null && $this->firstTry === false
                ? SolvingTimePrediction::predicted($skillRepeat, $source, CandidatePredictionCalculator::REPEAT_SKILL_VERSION)
                : null,
            $correctedRepeat !== null && $skillRepeat !== null && $this->firstTry === false
                ? SolvingTimePrediction::predicted($correctedRepeat, $source, CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION)
                : null,
            $playerCorrectedRepeat instanceof TimePredictionResult && $skillRepeat !== null && $this->firstTry === false
                ? SolvingTimePrediction::predicted($playerCorrectedRepeat, $source, CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION)
                : null,
            $refinedRepeat instanceof TimePredictionResult && $playerCorrectedRepeat instanceof TimePredictionResult && $skillRepeat !== null && $this->firstTry === false
                ? SolvingTimePrediction::predicted($refinedRepeat, $source, CandidatePredictionCalculator::REFINED_REPEAT_VERSION)
                : null,
            $playerCorrectedRepeat === false,
            $refinedRepeat === false,
        );
    }

    /**
     * What v12 is built on when everything is computed at once: v11's repeat, or v7's first try - null = nothing to build
     * on (v11 has none or failed, the first try is not predictable).
     */
    public function ownRecordBase(): null|SolvingTimePrediction
    {
        $base = $this->firstTry ? $this->candidate : $this->refinedRepeat;

        return $base !== null && $base->result !== null && $base->result->isPersonalized !== $this->firstTry ? $base : null;
    }

    /**
     * The same predictions with v12's: null = none, false = its computation failed ($ownRecordFailed).
     */
    public function withOwnRecord(null|false|TimePredictionResult $ownRecord, TimePredictionSource $source): self
    {
        return new self(
            $this->statistical,
            $this->firstTry,
            $this->imageEstimate,
            $this->image,
            $this->blend,
            $this->candidate,
            $this->skillRepeat,
            $this->correctedRepeat,
            $this->playerCorrectedRepeat,
            $this->refinedRepeat,
            $this->playerCorrectedRepeatFailed,
            $this->refinedRepeatFailed,
            $ownRecord instanceof TimePredictionResult ? SolvingTimePrediction::predicted($ownRecord, $source, CandidatePredictionCalculator::OWN_RECORD_VERSION) : null,
            $ownRecord === false,
        );
    }

    /**
     * The same predictions with v13's, after withOwnRecord(): null = none, false = its computation failed ($usualChangeFailed).
     */
    public function withUsualChange(null|false|TimePredictionResult $usualChange, TimePredictionSource $source): self
    {
        return new self(
            $this->statistical,
            $this->firstTry,
            $this->imageEstimate,
            $this->image,
            $this->blend,
            $this->candidate,
            $this->skillRepeat,
            $this->correctedRepeat,
            $this->playerCorrectedRepeat,
            $this->refinedRepeat,
            $this->playerCorrectedRepeatFailed,
            $this->refinedRepeatFailed,
            $this->ownRecord,
            $this->ownRecordFailed,
            $usualChange instanceof TimePredictionResult && $this->firstTry === false
                ? SolvingTimePrediction::predicted($usualChange, $source, CandidatePredictionCalculator::USUAL_CHANGE_VERSION)
                : null,
            $usualChange === false,
        );
    }

    /**
     * A first try: the statistical prediction (null = no pace or no difficulty), and the image / blend ones when the
     * puzzle had an estimate.
     */
    public static function firstTry(
        TimePredictionSource $source,
        null|TimePredictionResult $statistical,
        null|ImagePriorInput $imageEstimate = null,
        null|TimePredictionResult $image = null,
        null|TimePredictionResult $blend = null,
    ): self {
        return new self(
            self::prediction($statistical, $source),
            true,
            $imageEstimate,
            $imageEstimate !== null ? self::prediction($image, $source) : null,
            $imageEstimate !== null ? self::prediction($blend, $source) : null,
        );
    }

    private static function prediction(null|TimePredictionResult $result, TimePredictionSource $source): SolvingTimePrediction
    {
        return $result !== null
            ? SolvingTimePrediction::predicted($result, $source)
            : SolvingTimePrediction::notPredictable($source);
    }
}
