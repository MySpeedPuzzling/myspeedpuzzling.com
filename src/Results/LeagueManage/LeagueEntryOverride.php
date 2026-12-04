<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * One entry the organiser set by hand (league_entry_link): it counts for `entrantId` (null = not in this league),
 * `substitute`, and - for a make-up night - for `weekId` instead of its own week.
 */
readonly final class LeagueEntryOverride
{
    public function __construct(
        public string $entryRef,
        public null|string $roundId,
        public null|string $entrantId,
        public bool $substitute,
        public null|string $weekId,
    ) {
    }
}
