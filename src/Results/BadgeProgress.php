<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\BadgeProgressUnit;
use SpeedPuzzling\Web\Value\BadgeTier;

readonly final class BadgeProgress
{
    public function __construct(
        public BadgeTier $nextTier,
        public int $currentValue,
        public int $targetValue,
        public int $percent,
        /** Counters compare "how many so far" upward; the speed achievements compare times downward. */
        public BadgeProgressUnit $unit = BadgeProgressUnit::Count,
    ) {
    }

    /**
     * The number a page shows: a goal that is reached but not counted yet says "5 / 5", never "11 / 5". A time is
     * shown as it is - it counts downwards.
     */
    public function shownValue(): int
    {
        return $this->unit === BadgeProgressUnit::Count ? min($this->currentValue, $this->targetValue) : $this->currentValue;
    }
}
