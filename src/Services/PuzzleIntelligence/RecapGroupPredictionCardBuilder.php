<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Results\RecapGroupPredicted;
use SpeedPuzzling\Web\Results\RecapGroupPredictionCard;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;
use SpeedPuzzling\Web\Value\RecapPredictionOutcome;
use SpeedPuzzling\Web\Value\RoughEstimateNote;

/**
 * The recap's pair/team card (D6: the frozen prediction + "Your next try together", docs/features/pair-team-predictions/
 * README.md) - pure, like RecapPredictionCardBuilder, whose tone and bar it shares: never failure wording, slower is calm
 * slate, the outcome read against the window as shown so headline, dot and end labels agree with the numbers.
 *
 * Rough (D5 + the gate verdict after step 1 - LineUpEstimate::$rough already carries the gate): no "likely" window and no
 * bar; the estimate "≈ 42 min" and the time, the verdict against the estimate (within a minute = on it). No "1 in 2"
 * fact either way: the windows' hit rates are not confirmed on live rows yet, so nothing quotes one.
 */
readonly final class RecapGroupPredictionCardBuilder
{
    /** A rough estimate has no window: a time within this of it reads "right on" */
    public const int ROUGH_INSIDE_SECONDS = 60;

    public function __construct(
        private PredictionWindowFormatter $windowFormatter,
        private PuzzlingTimeFormatter $timeFormatter,
    ) {
    }

    /**
     * @param null|LineUpEstimate $predicted the frozen prediction (GetGroupShownPrediction) - null: none was made
     * @param null|LineUpEstimate $nextTry the line-up's estimate now (only for a member of it - $full)
     * @param list<string> $guestNames the guests of the result's own line-up - the one the frozen row was made for (its
     *                                 fingerprint drops the row when the line-up changes); they only say WHY a stored
     *                                 rough prediction was rough, never whether it was
     */
    public function build(null|LineUpEstimate $predicted, null|int $timeSeconds, int $size, null|LineUpEstimate $nextTry, bool $full, array $guestNames = []): null|RecapGroupPredictionCard
    {
        $predictedPart = $predicted !== null && $timeSeconds !== null && $timeSeconds > 0 && $predicted->predictedSeconds > 0
            ? $this->predicted($predicted, $timeSeconds)
            : null;
        $nextTry = $full && $nextTry !== null && $nextTry->predictedSeconds > 0 ? $nextTry : null;

        if ($predictedPart === null && $nextTry === null) {
            return null;
        }

        [$basisKey, $basisParams] = $predicted !== null ? self::basis($predicted) : ['', []];

        return new RecapGroupPredictionCard(
            pair: $size <= 2,
            predicted: $predictedPart,
            basisKey: $full && $predictedPart !== null ? $basisKey : '',
            basisParams: $full ? $basisParams : [],
            nextTry: $nextTry,
            nextTryText: $nextTry !== null ? $this->windowFormatter->margin($nextTry->roundedSeconds()) : null,
            nextTryRangeText: $nextTry !== null && !$nextTry->rough ? $this->windowFormatter->range($nextTry->window()) : null,
            full: $full,
            roughNote: $predictedPart !== null && $predictedPart->rough
                ? RoughEstimateNote::of($guestNames, 'recap_prediction.group.rough_label', $full ? 'recap_prediction.group.rough_guest' : 'recap_prediction.group.rough_guest_other')
                : null,
        );
    }

    private function predicted(LineUpEstimate $predicted, int $timeSeconds): RecapGroupPredicted
    {
        $timeText = $this->timeFormatter->shortTime($timeSeconds);
        $estimate = $predicted->roundedSeconds();
        $estimateText = $this->windowFormatter->margin($estimate);

        if ($predicted->rough) {
            $margin = $timeSeconds - $estimate;

            return new RecapGroupPredicted(
                outcome: match (true) {
                    abs($margin) < self::ROUGH_INSIDE_SECONDS => RecapPredictionOutcome::Inside,
                    $margin < 0 => RecapPredictionOutcome::Ahead,
                    default => RecapPredictionOutcome::Past,
                },
                rough: true,
                marginText: $this->windowFormatter->margin($margin),
                farPast: false,
                timeText: $timeText,
                estimateText: $estimateText,
                rangeText: null,
                lowLabel: null,
                highLabel: null,
                band50Left: null,
                band50Width: null,
                band80Left: null,
                band80Width: null,
                dot: null,
            );
        }

        $window = $predicted->window();
        $range80 = $predicted->range80();
        $margin = $window->marginOf($timeSeconds);
        [$lowLabel, $highLabel] = $this->windowFormatter->ends($window);
        [$band50Left, $band50Width, $band80Left, $band80Width, $dot] = RecapPredictionCardBuilder::bar($window, $range80, $timeSeconds);

        return new RecapGroupPredicted(
            outcome: match (true) {
                $margin < 0 => RecapPredictionOutcome::Ahead,
                $margin > 0 => RecapPredictionOutcome::Past,
                default => RecapPredictionOutcome::Inside,
            },
            rough: false,
            marginText: $this->windowFormatter->margin($margin),
            farPast: $margin > $window->highSeconds - $window->lowSeconds,
            timeText: $timeText,
            estimateText: $estimateText,
            rangeText: $this->windowFormatter->range($window),
            lowLabel: $lowLabel,
            highLabel: $highLabel,
            band50Left: $band50Left,
            band50Width: $band50Width,
            band80Left: $band80Left,
            band80Width: $band80Width,
            dot: $dot,
        );
    }

    /**
     * What it rested on, from what the line-up shares only (D6) - never a fact about one member
     *
     * @return array{0: string, 1: array<string, int|string>}
     */
    public static function basis(LineUpEstimate $estimate): array
    {
        $prefix = 'recap_prediction.group.basis.';

        return match ($estimate->basis) {
            LineUpEstimateBasis::OwnTime => [$prefix . 'own_time', []],
            LineUpEstimateBasis::Together => [$prefix . 'together', ['%count%' => max(1, $estimate->resultsTogether)]],
            LineUpEstimateBasis::Members => [$prefix . 'members', []],
        };
    }
}
