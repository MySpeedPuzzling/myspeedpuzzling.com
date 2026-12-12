<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;

/**
 * The token owner's own predicted time for a puzzle (Puzzle Insights) -
 * members-only and self-only, exactly as on the website. An endpoint returns
 * null for this object when the owner is not entitled (not a member, opted out
 * of time predictions, machine token, no results:read); when present, every
 * field is null and is_personalized false if there is nothing to predict from.
 *
 * range_low/high_seconds = the calibrated 50 % "likely" window (half of solves
 * land inside it), range80_low/high_seconds = the 80 % range around it (null for
 * predictions stored before model v3, which have no 80 % range). Both raw seconds -
 * the website rounds them for display, the API never does.
 *
 * A pair/team result's prediction (POST of a time with group_players) fills the same
 * fields from its frozen line-up estimate: is_personalized = it rested on the line-up's own
 * earlier time on the puzzle; personal_solve_count / predicted_attempt_number /
 * last_time_seconds null; a rough estimate (not enough data on the line-up or the puzzle yet) has every range
 * null - only predicted_seconds.
 */
final class TimePredictionResponse
{
    public function __construct(
        public null|int $predictedSeconds,
        public null|int $rangeLowSeconds,
        public null|int $rangeHighSeconds,
        public null|int $range80LowSeconds,
        public null|int $range80HighSeconds,
        public bool $isPersonalized,
        public null|int $personalSolveCount,
        public null|int $predictedAttemptNumber,
        public null|int $lastTimeSeconds,
    ) {
    }

    public static function fromResult(null|TimePredictionResult $prediction): self
    {
        return new self(
            predictedSeconds: $prediction?->predictedSeconds,
            rangeLowSeconds: $prediction?->rangeLowSeconds,
            rangeHighSeconds: $prediction?->rangeHighSeconds,
            range80LowSeconds: $prediction?->range80LowSeconds,
            range80HighSeconds: $prediction?->range80HighSeconds,
            isPersonalized: $prediction !== null && $prediction->isPersonalized,
            personalSolveCount: $prediction?->personalSolveCount,
            predictedAttemptNumber: $prediction?->predictedAttemptNumber,
            lastTimeSeconds: $prediction?->lastTimeSeconds,
        );
    }

    /**
     * A pair/team result's frozen prediction (GetGroupShownPrediction); null = nothing was predicted (all fields null)
     */
    public static function fromLineUpEstimate(null|LineUpEstimate $estimate): self
    {
        $windows = $estimate !== null && !$estimate->rough;

        return new self(
            predictedSeconds: $estimate?->predictedSeconds,
            rangeLowSeconds: $windows ? $estimate->range50Low : null,
            rangeHighSeconds: $windows ? $estimate->range50High : null,
            range80LowSeconds: $windows ? $estimate->range80Low : null,
            range80HighSeconds: $windows ? $estimate->range80High : null,
            isPersonalized: $estimate !== null && $estimate->basis === LineUpEstimateBasis::OwnTime,
            personalSolveCount: null,
            predictedAttemptNumber: null,
            lastTimeSeconds: null,
        );
    }
}
