<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PredictionZone;
use SpeedPuzzling\Web\Value\RecapTextSet;

/**
 * The "what was predicted" half of RecapGroupPredictionCard: the zone of the time and the bar for a firm prediction; a
 * rough one has neither, only our guess and the time.
 */
final readonly class RecapGroupPredicted
{
    public function __construct(
        // null for a rough estimate
        public null|PredictionZone $zone,
        // Which set the headline and the message were drawn from; null = somebody outside the line-up looks
        public null|RecapTextSet $textSet,
        public null|string $headlineKey,
        public null|string $messageKey,
        public bool $rough,
        public string $timeText,
        // "42 min" - the estimate as shown (EstimateTime, inside its window)
        public string $estimateText,
        public null|string $rangeText,
        // The end of the whole range, for a time past the likely window but inside it; null otherwise
        public null|string $slowerLimitText,
        public null|PredictionZoneBar $bar,
        // "Puzzle number 6 together!" - null for the first one and for anybody outside the line-up
        public null|int $nthTogether,
    ) {
    }
}
