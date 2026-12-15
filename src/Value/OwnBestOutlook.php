<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a prediction for a puzzle the player has solved before stands next to their own best time on it - what the puzzle
 * page and the recap's next try say about it (docs/features/insights/prediction-feel.md, decision 13). A prediction at or
 * over the best time is true on average, yet a bare "≈ 50 min for you" next to an own 49:15 reads as "you will be
 * slower": there the best time leads (on the recap's next try the range) and the words are about how good it is.
 *
 * Measured on 80,000 repeats since March 2026 (v12): a new best came in 37 % of `BarHigh`, 70 % of `WithinReach` and 94 %
 * of `Likely` - so only `Likely` says that one is coming, and `BarHigh` never promises one.
 */
enum OwnBestOutlook: string
{
    case BarHigh = 'bar_high';
    case WithinReach = 'within_reach';
    case Likely = 'likely';

    /** From this share under the best time on, 9 of 10 solves were a new best */
    private const float LIKELY_UNDER = 0.95;

    /** How many texts each case has (insights.estimate.own_best.<case>.<number>) */
    public const int TEXTS = 3;

    /**
     * @param int $shownSeconds the time as the player reads it: rounded, it can reach the best time when the prediction
     *                          itself is just under it
     */
    public static function of(int $predictedSeconds, int $shownSeconds, int $bestSeconds): self
    {
        return match (true) {
            max($predictedSeconds, $shownSeconds) >= $bestSeconds => self::BarHigh,
            $predictedSeconds > $bestSeconds * self::LIKELY_UNDER => self::WithinReach,
            default => self::Likely,
        };
    }

    public function translationKey(int $number): string
    {
        return 'insights.estimate.own_best.' . $this->value . '.' . $number;
    }
}
