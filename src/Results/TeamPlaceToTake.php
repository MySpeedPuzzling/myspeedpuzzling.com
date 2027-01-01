<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A place in a pair or team that its captain wrote somebody down for, as the page of their personal link shows it before they take it
 * (GetTeamPlacesToTake)
 */
readonly final class TeamPlaceToTake
{
    public function __construct(
        public RegistrationRound $round,
        public null|string $teamName,
        // Who registered the pair or team, null = the organisers look after it
        public null|string $captainName,
        /** @var list<string> everybody in it but the person themselves */
        public array $others,
    ) {
    }

    /** `pair` or `team`: the last part of a translation key */
    public function kind(): string
    {
        return $this->round->category->value === 'duo' ? 'pair' : 'team';
    }
}
