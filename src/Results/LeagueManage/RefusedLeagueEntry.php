<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * "Where does it count?" of one entry as it was sent and refused (LeagueTeamsEntryLinkController): the teams page opens
 * its form again with what was chosen and says why.
 */
readonly final class RefusedLeagueEntry
{
    public function __construct(
        public string $entryRef,
        public string $entrantId,
        public string $weekId,
        public bool $substitute,
        public string $message,
        // The reason is about the week, not the team
        public bool $aboutWeek,
    ) {
    }
}
