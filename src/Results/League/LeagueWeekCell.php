<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeagueCellStatus;

/**
 * One week of a team's row. `value` = the week value in the league's mode (seconds for the time modes, points, or basis points for percent_of_best); `points` / `percentBp` are set in their modes; `roundId` = the round the value came from (null for a missed week). The substitute mark is a flag next to the status.
 */
readonly final class LeagueWeekCell
{
    public function __construct(
        public LeagueCellStatus $status,
        public null|int $value = null,
        public null|int $points = null,
        public null|int $percentBp = null,
        public bool $dropped = false,
        public bool $playedTwice = false,
        public bool $withSubstitute = false,
        public null|string $roundId = null,
    ) {
    }
}
