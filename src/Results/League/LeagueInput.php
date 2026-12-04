<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * Everything LeagueCalculator::compute() needs, built by LeagueReader. `limitsByWeekDivision` is keyed by weekDivisionKey().
 */
readonly final class LeagueInput
{
    /**
     * @param list<LeagueWeekInput> $weeks in their order
     * @param list<LeagueDivisionInput> $divisions in their order - empty = the league has no divisions
     * @param list<LeagueGroupInput> $groups in their order
     * @param array<string, LeagueEntrantInput> $entrants by id
     * @param list<LeagueRoundCell> $cells
     * @param array<string, LeagueWeekLimit> $limitsByWeekDivision
     */
    public function __construct(
        public array $weeks,
        public array $divisions,
        public array $groups,
        public array $entrants,
        public array $cells,
        public array $limitsByWeekDivision = [],
    ) {
    }

    /**
     * The key of a (week, league division) pair - '' for the division of a league without divisions.
     */
    public static function weekDivisionKey(string $weekId, null|string $divisionId): string
    {
        return strtolower($weekId) . '|' . strtolower((string) $divisionId);
    }
}
