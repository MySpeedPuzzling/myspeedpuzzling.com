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

    /**
     * Each team's usual division - where most of its values were earned; a tie goes to the team's own division, then to
     * the one played in last. The pages say it once after the name and mark only the values from elsewhere.
     *
     * @param array<string, LeagueViewTeam> $teams by id
     *
     * @return array<string, string> team id => division id
     */
    public function usualDivisions(array $teams): array
    {
        $usual = [];

        foreach ($this->table->rows as $row) {
            $counts = [];
            $last = null;

            foreach ($row->cells as $cell) {
                if ($cell->divisionId !== null && $cell->roundId !== null) {
                    $counts[$cell->divisionId] = ($counts[$cell->divisionId] ?? 0) + 1;
                    $last = $cell->divisionId;
                }
            }

            if ($counts === []) {
                continue;
            }

            $most = max($counts);
            $own = ($teams[$row->entrantId] ?? null)?->divisionId;
            $usual[$row->entrantId] = match (true) {
                $own !== null && ($counts[$own] ?? 0) === $most => $own,
                $last !== null && $counts[$last] === $most => $last,
                default => (string) array_search($most, $counts, true),
            };
        }

        return $usual;
    }
}
