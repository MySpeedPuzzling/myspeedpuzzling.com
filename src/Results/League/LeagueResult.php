<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * What LeagueCalculator::compute() returns.
 */
readonly final class LeagueResult
{
    /**
     * @param list<LeagueTable> $tables one per division, in the divisions' order
     * @param list<LeagueGroupTable> $groupTables one per division where sides have teams
     * @param list<LeagueAwardLine> $awards one per award strategy on, per division
     * @param list<LeagueWarning> $warnings
     * @param null|LeagueOverall $overall the table across the divisions (moving-divisions.md Part 3) - null = none
     */
    public function __construct(
        public array $tables,
        public array $groupTables,
        public array $awards = [],
        public array $warnings = [],
        public null|LeagueOverall $overall = null,
    ) {
    }
}
