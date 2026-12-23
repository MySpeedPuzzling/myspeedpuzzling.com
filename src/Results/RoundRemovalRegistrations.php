<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What goes with a round people registered for (GetRoundRemovalRegistrations) - said before it is deleted. Names are the
 * organiser's record.
 */
readonly final class RoundRemovalRegistrations
{
    public function __construct(
        public int $places,
        public int $waiting,
        // They wait for nothing else and have no place: their registration ends with the round
        public int $waitingOnlyHere,
        /** @var array<string, string> participant id => name: their place here is paid - the payment stays theirs, for another round */
        public array $paid,
    ) {
    }

    /** The organiser's yes is for exactly these payments and this many people */
    public function hash(): string
    {
        $paid = array_keys($this->paid);
        sort($paid);

        return hash('xxh128', implode(',', $paid) . '|' . $this->places . '|' . $this->waiting . '|' . $this->waitingOnlyHere);
    }
}
