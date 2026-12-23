<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\RoundRegistration;

/**
 * One row of the event's list as the database holds it, between two steps of RoundRegistrationSequencesTest
 */
readonly final class SequencePerson
{
    /**
     * @param array<string, null|string> $places round id => the pair they are in there
     * @param list<string> $asked rounds they wait for - also where the wait only rests under a place they got meanwhile
     * @param int $payments payments of theirs, whatever round each was made for
     * @param bool $isPaidForTheEvent said of the whole event, not of a round
     * @param list<string> $chosen rounds they asked for themselves on a name of the organiser's list
     * @param bool $isHere checked in at the event - the host may let in somebody who only waits
     */
    public function __construct(
        public string $id,
        public null|string $playerId,
        public string $name,
        public bool $isTheirOwnRow,
        public bool $isOnTheEventsWaitlist,
        public array $places,
        public array $asked,
        public int $payments,
        public bool $isPaidForTheEvent,
        public array $chosen,
        public bool $isHere,
    ) {
    }

    /**
     * Who it is: the player, or the name itself while it is nobody's
     */
    public function key(): string
    {
        return $this->playerId ?? $this->id;
    }

    /**
     * @return list<string>
     */
    public function waits(): array
    {
        return array_values(array_diff($this->asked, array_keys($this->places)));
    }
}
