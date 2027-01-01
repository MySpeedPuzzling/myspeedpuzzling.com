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
        /** @var list<RoundPayment> payments that go with the rounds given back - the person said yes to each */
        public array $released = [],
        // Rounds ahead they have a place in afterwards, and rounds they wait for
        public int $placesCount = 0,
        public int $waitsCount = 0,
        // Rounds they had before stay theirs beside the added ones - over or ahead, a place or a wait
        public bool $keepsOthers = false,
        /** @var list<string> of the cancelled ones: they give the whole pair or team back */
        public array $wholeTeamRoundIds = [],
    ) {
    }

    public function isOfWholeTeam(string $roundId): bool
    {
        return in_array($roundId, $this->wholeTeamRoundIds, true);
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
