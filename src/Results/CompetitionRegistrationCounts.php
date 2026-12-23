<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class CompetitionRegistrationCounts
{
    public function __construct(
        public int $spotsTaken,
        public int $waitlisted,
    ) {
    }

    public function isFull(null|int $capacity): bool
    {
        return $capacity !== null && $this->spotsTaken >= $capacity;
    }

    /**
     * Where people choose their rounds (registration.md "Per round"): a spot for more people - one that got free belongs to
     * the people already waiting, so nobody new is let past them.
     *
     * @param int $waitingThemselves how many of these people are on the waitlist already
     */
    public function hasRoomPastTheWaitlist(null|int $capacity, int $people, int $waitingThemselves = 0): bool
    {
        return $capacity === null || $this->spotsTaken + $this->waitlisted - $waitingThemselves + $people <= $capacity;
    }
}
