<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\RoundPeople;

/**
 * What copying a round's people does in one other round (CopiedRoundPeople).
 */
readonly final class RoundPeopleOfRound
{
    /**
     * @param list<AddedRoundPerson> $added by pair/team, then name
     * @param list<SkippedRoundPeople> $skipped by pair/team
     */
    public function __construct(
        public string $roundId,
        public string $name,
        public array $added,
        public array $skipped,
    ) {
    }
}
