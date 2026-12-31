<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class CompetitionRegistrationCounts
{
    public function __construct(
        // People
        public int $spotsTaken,
        public int $waitlisted,
        // Places of whole pairs and teams nobody has a name for yet - taken, and what waiting ones need besides their captain
        // (TeamPlaces)
        public int $freeTeamPlaces = 0,
        public int $awaitedTeamPlaces = 0,
    ) {
    }

    /** ... once somebody left their pair or team, or it ended with them (less than 0) */
    public function withSeatsLeft(int $seats): self
    {
        return new self($this->spotsTaken, $this->waitlisted, $this->freeTeamPlaces + $seats, $this->awaitedTeamPlaces);
    }

    public function placesTaken(): int
    {
        return $this->spotsTaken + $this->freeTeamPlaces;
    }

    public function isFull(null|int $capacity): bool
    {
        return $this->hasRoomFor($capacity, 1) === false;
    }

    public function hasRoomFor(null|int $capacity, int $people): bool
    {
        return $capacity === null || $this->placesTaken() + $people <= $capacity;
    }

    /**
     * Where people choose their rounds (registration.md "Per round"): a spot for more people - one that got free belongs to
     * the people already waiting, so nobody new is let past them.
     *
     * @param int $waitingThemselves how many of these people are on the waitlist already
     */
    public function hasRoomPastTheWaitlist(null|int $capacity, int $people, int $waitingThemselves = 0): bool
    {
        return $capacity === null || $this->placesTaken() + $this->waitlisted + $this->awaitedTeamPlaces - $waitingThemselves + $people <= $capacity;
    }
}
