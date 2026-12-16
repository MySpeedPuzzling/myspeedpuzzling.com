<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\RoundPeople;

use SpeedPuzzling\Web\Value\RoundPeopleSkipReason;

/**
 * Somebody (or a whole pair/team) left as they are in another round, and why - RoundPeopleOfRound.
 */
readonly final class SkippedRoundPeople
{
    /**
     * @param list<array{participantId: string, name: string}> $people whom it is about, by name
     * @param null|string $other the other pair/team or league the reason names (InAnotherTeam, OtherLeagueTeam), or the
     *                           sheet's own reason code (NotSaved)
     */
    public function __construct(
        public RoundPeopleSkipReason $reason,
        // The pair/team of the round the people are copied from
        public string $sourceTeamId,
        public string $teamLabel,
        public array $people,
        public null|string $targetTeamId = null,
        public null|string $other = null,
    ) {
    }
}
