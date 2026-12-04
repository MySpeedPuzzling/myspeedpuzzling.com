<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * Everything LeagueCalculator::compute() needs, built by LeagueReader. `limitsByWeekDivision` and `countedByWeekDivision` (a week counts for one division once
 * every regular round mapped to it is in - plan §3.2.4) are keyed by weekDivisionKey().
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
     * @param array<string, bool> $countedByWeekDivision a missing key = the week's own `counted`
     */
    public function __construct(
        public array $weeks,
        public array $divisions,
        public array $groups,
        public array $entrants,
        public array $cells,
        public array $limitsByWeekDivision = [],
        public array $countedByWeekDivision = [],
    ) {
    }

    /**
     * Whether a week counts now for a division (null = the league has no divisions).
     */
    public function isCounted(LeagueWeekInput $week, null|string $divisionId): bool
    {
        return $week->countsAtAll && ($this->countedByWeekDivision[self::weekDivisionKey($week->id, $divisionId)] ?? $week->counted);
    }

    /**
     * The key of a (week, league division) pair - '' for the division of a league without divisions.
     */
    public static function weekDivisionKey(string $weekId, null|string $divisionId): string
    {
        return strtolower($weekId) . '|' . strtolower((string) $divisionId);
    }
}
