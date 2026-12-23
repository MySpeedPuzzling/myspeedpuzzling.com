<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * One of the people who manage a league, through its home (LeagueHomeTeam) or by themselves (LeagueManager) - shown on the league's organiser pages only.
 */
readonly final class LeagueHomePerson
{
    public function __construct(
        public string $playerId,
        public null|string $name,
        public string $code,
        // Created the series or the organization
        public bool $creator,
    ) {
    }
}
