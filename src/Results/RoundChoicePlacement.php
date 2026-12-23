<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * One chosen round and what the person got in it: a place, or their number on its waitlist
 */
readonly final class RoundChoicePlacement
{
    public function __construct(
        public RegistrationRound $round,
        public null|int $waitlistPosition,
        // They had asked for it before, on a name they let go of: their turn stays. Null = now
        public null|DateTimeImmutable $askedAt = null,
    ) {
    }

    public function isWaiting(): bool
    {
        return $this->waitlistPosition !== null;
    }
}
