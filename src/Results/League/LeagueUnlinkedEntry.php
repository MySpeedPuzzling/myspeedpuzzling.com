<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * Organiser only: an entry of a league round that resolves to no team ("Not in the league yet"), with the names on it
 * and the teams suggested by name (never linked by name).
 */
readonly final class LeagueUnlinkedEntry
{
    /**
     * @param list<string> $names
     * @param list<string> $suggestions team ids
     */
    public function __construct(
        public string $weekId,
        public string $roundId,
        public string $entryRef,
        public array $names,
        public array $suggestions = [],
        // Divisions from the event (moving-divisions.md Part 1): the league division the entry plays in, else null
        public null|string $divisionId = null,
    ) {
    }
}
