<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundTimezone;

readonly final class OnlineEveningPrefillRound
{
    public function __construct(
        public RoundCategory $category,
        // The moment it started, null = its time was not known
        public null|DateTimeImmutable $startsAt,
        public null|int $minutesLimit,
        public null|int $teamSize,
    ) {
    }

    /**
     * "19:30" in the zone the new evening uses: in the round's own zone the time it was typed as, in another zone the same
     * moment said there - never its numbers under a zone they were not typed in
     */
    public function startTimeIn(string $zone): null|string
    {
        return $this->startsAt === null ? null : RoundTimezone::toLocal($this->startsAt, $zone)->format('H:i');
    }
}
