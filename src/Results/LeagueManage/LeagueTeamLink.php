<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * A stored link of an event participant to a league team (league_entrant_link) as the teams page lists it: `refused`
 * = "Not this team" (kept so that nothing derives the pair again).
 */
readonly final class LeagueTeamLink
{
    public function __construct(
        public string $entrantId,
        public string $participantId,
        public string $participantName,
        public string $competitionName,
        public bool $refused,
        public bool $substitute,
        public string $via,
    ) {
    }
}
