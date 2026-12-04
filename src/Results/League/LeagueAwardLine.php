<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * One award line of one division (a LeagueAward strategy - J20: many may be on): its key and name, and the teams on it
 * in order (hidden teams skipped).
 */
readonly final class LeagueAwardLine
{
    /**
     * @param list<LeagueAwardEntry> $entries
     */
    public function __construct(
        public string $key,
        public string $nameKey,
        public null|string $divisionId,
        public array $entries,
    ) {
    }
}
