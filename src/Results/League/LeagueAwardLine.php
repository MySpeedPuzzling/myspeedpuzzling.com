<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeagueValueFormat;

/**
 * One award line of one division (a LeagueAward strategy - J20: many may be on): its key and name, and the teams on it
 * in order (hidden teams skipped, the next moves up); `format` = the unit of their values.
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
        public LeagueValueFormat $format = LeagueValueFormat::Count,
    ) {
    }
}
