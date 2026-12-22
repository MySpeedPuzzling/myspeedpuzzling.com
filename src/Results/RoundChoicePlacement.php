<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One chosen round and what the person got in it: a place, or their number on its waitlist
 */
readonly final class RoundChoicePlacement
{
    public function __construct(
        public RegistrationRound $round,
        public null|int $waitlistPosition,
    ) {
    }

    public function isWaiting(): bool
    {
        return $this->waitlistPosition !== null;
    }
}
