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
        /** @var array<string, string> participant id => name: paid here and in no other round - they stay marked as paid */
        public array $paidKept,
        /** @var array<string, string> participant id => name: paid here and in another round too - this payment is deleted */
        public array $paidLost,
    ) {
    }

    /** The organiser's yes is for exactly these payments and this many people */
    public function hash(): string
    {
        $kept = array_keys($this->paidKept);
        $lost = array_keys($this->paidLost);
        sort($kept);
        sort($lost);

        return hash('xxh128', implode(',', $kept) . '|' . implode(',', $lost) . '|' . $this->places . '|' . $this->waiting . '|' . $this->waitingOnlyHere);
    }
}
