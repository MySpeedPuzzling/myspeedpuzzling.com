<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * The table across a league's divisions (docs/features/leagues/moving-divisions.md Part 3, rule family `overall`): every
 * team, each counted week with the value its division scored it with (LeagueCalculator - score once, show many times).
 * A cell's `divisionId` is the division the value was earned in (or whose field a missed week was valued in) - shown as
 * a mark under the value only with `marks`. `table->divisionId` is null. `name` = the organiser's (null = "Overall" in
 * the reader's language), `first` = its tab before the divisions'.
 */
readonly final class LeagueOverall
{
    public function __construct(
        public LeagueTable $table,
        public null|string $name,
        public bool $first,
        public bool $marks,
    ) {
    }

    /**
     * The same table with other rows (the public view drops hidden teams' rows after ranking).
     */
    public function withTable(LeagueTable $table): self
    {
        return new self($table, $this->name, $this->first, $this->marks);
    }
}
