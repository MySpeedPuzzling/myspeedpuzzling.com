<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * From when on an organiser is shown changed answers. Marking the list as seen must not empty it while it is being read, nor may a reload or
 * a second tab: until an hour has passed without a look it is the same visit, and shows what changed since the visit before it.
 */
readonly final class RegistrationLookTimes
{
    private const string VISIT = '+1 hour';

    public function __construct(
        private DateTimeImmutable $shownSince,
        private DateTimeImmutable $lookedAt,
    ) {
    }

    public function shownAt(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now >= $this->lookedAt->modify(self::VISIT) ? $this->lookedAt : $this->shownSince;
    }
}
