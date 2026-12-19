<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * A team's row in a division table: `rank` null = not ranked (incomplete, listed after); `total` in the unit of the table (`LeagueTable::$format`); `played` = weeks with a score, `kept` = the weeks counted in the total.
 */
readonly final class LeagueRow
{
    /**
     * @param array<string, LeagueWeekCell> $cells by week id - every week of the league
     */
    public function __construct(
        public string $entrantId,
        public null|int $rank,
        public bool $complete,
        public null|int $total,
        public int $played,
        public int $kept,
        public array $cells,
    ) {
    }

    /**
     * Nothing of the team's in this table: not one week played, and not one night with a substitute that does not count
     * either (its week is a missed one, marked "*" - they were there). Such a row is named under the table, not in it.
     */
    public function neverPlayed(): bool
    {
        return $this->played === 0
            && $this->rank === null
            && array_filter($this->cells, static fn (LeagueWeekCell $cell): bool => $cell->withSubstitute) === [];
    }
}
