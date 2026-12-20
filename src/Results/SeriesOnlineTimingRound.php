<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\OnlineSeasonRound;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * One round of a coming date on "Online timing for all dates" (GetSeriesOnlineTiming)
 */
readonly final class SeriesOnlineTimingRound
{
    public function __construct(
        public string $id,
        public string $name,
        public DateTimeImmutable $startsAt,
        public string $timezone,
        public bool $startTimeKnown,
        public bool $dayKnown,
        public RoundCategory $category,
        public null|int $minutesLimit,
        public OnlineSeasonRound $state,
    ) {
    }
}
