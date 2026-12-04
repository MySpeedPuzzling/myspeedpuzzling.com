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
     * @param list<LeagueWarning> $warnings
     */
    public function __construct(
        public array $tables,
        public array $groupTables,
        public LeagueAwards $awards,
        public array $warnings = [],
    ) {
    }
}
