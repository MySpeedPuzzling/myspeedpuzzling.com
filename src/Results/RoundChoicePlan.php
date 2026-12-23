<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\CompetitionDivision;

/**
 * What a choice of rounds comes to (RoundRegistrations::plan()) - decided and checked, nothing changed yet
 */
readonly final class RoundChoicePlan
{
    public function __construct(
        /** @var list<RoundChoicePlacement> */
        public array $added,
        /** @var list<string> */
        public array $cancelledRoundIds,
        public null|CompetitionDivision $division,
        // The person holds a place in at least one round afterwards
        public bool $holdsAPlace,
        // ... or waits for one
        public bool $waits,
        // They paid for the event before they had any round: the payment goes to the rounds they get now
        public bool $isPaidAlready = false,
        // Rounds ahead they have a place in afterwards, and rounds they wait for
        public int $placesCount = 0,
        public int $waitsCount = 0,
    ) {
    }

    public function leavesNothing(): bool
    {
        return $this->holdsAPlace === false && $this->waits === false;
    }

    /** @return list<RoundChoicePlacement> */
    public function placed(): array
    {
        return array_values(array_filter($this->added, static fn (RoundChoicePlacement $placement): bool => $placement->isWaiting() === false));
    }

    /** @return list<RoundChoicePlacement> */
    public function waiting(): array
    {
        return array_values(array_filter($this->added, static fn (RoundChoicePlacement $placement): bool => $placement->isWaiting()));
    }
}
