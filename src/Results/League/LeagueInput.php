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
     * @param array<string, bool> $waitingByWeekDivision a counted (week, division) with a regular night not recorded yet
     *     (organiser view): a team without a result there waits - neither missed nor scored, nor one of its weeks yet
     * @param array<string, bool> $outsideSeasonByWeekDivision a counting week with regular rounds of other divisions
     *     only - not part of this division's season (its `weeksCounting`)
     */
    public function __construct(
        public array $weeks,
        public array $divisions,
        public array $groups,
        public array $entrants,
        public array $cells,
        public array $limitsByWeekDivision = [],
        public array $countedByWeekDivision = [],
        public array $waitingByWeekDivision = [],
        public array $outsideSeasonByWeekDivision = [],
    ) {
    }

    /**
     * Whether a counted week still waits for a night of the division (null = the league has no divisions).
     */
    public function isWaiting(LeagueWeekInput $week, null|string $divisionId): bool
    {
        return $this->waitingByWeekDivision[self::weekDivisionKey($week->id, $divisionId)] ?? false;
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
