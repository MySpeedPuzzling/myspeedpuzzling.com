<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * A team's row in a division table: `rank` null = not ranked (incomplete, listed after); `total` in the mode's unit (seconds, points, basis points); `played` = weeks with a score, `kept` = the weeks counted in the total.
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
}
