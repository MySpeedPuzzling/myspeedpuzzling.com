<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RecapPredictionOutcome;

/**
 * The "what was predicted" half of RecapGroupPredictionCard: the outcome against the shown window (a firm prediction) or
 * against the rough estimate (no window: within a minute = inside), and the bar positions (firm only - percentages of the
 * bar, RecapPredictionCardBuilder::bar()).
 */
final readonly class RecapGroupPredicted
{
    public function __construct(
        public RecapPredictionOutcome $outcome,
        public bool $rough,
        public string $marginText,
        public bool $farPast,
        public string $timeText,
        // "≈ 42 min" - the estimate as shown (EstimateTime, inside its window)
        public string $estimateText,
        public null|string $rangeText,
        public null|string $lowLabel,
        public null|string $highLabel,
        public null|float $band50Left,
        public null|float $band50Width,
        public null|float $band80Left,
        public null|float $band80Width,
        public null|float $dot,
    ) {
    }
}
