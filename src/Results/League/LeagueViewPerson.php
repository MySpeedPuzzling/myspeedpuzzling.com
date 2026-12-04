<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * A person shown on a league team: masked the way OfficialEntrantsView masks them (a private profile shows no code and
 * no link).
 */
readonly final class LeagueViewPerson
{
    public function __construct(
        public string $name,
        public null|string $country,
        public null|string $playerCode,
        public bool $linkProfile,
        // The profile to link (only when linkProfile) - for the HTML pages; never in LeaguePublicJson or the API
        public null|string $playerId = null,
    ) {
    }
}
