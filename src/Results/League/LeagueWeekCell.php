<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeagueCellStatus;

/**
 * One week of a team's row. `value` = the week value in the unit of the table (`LeagueTable::$format` - the scoring mode's LeagueValueFormat); `roundId` = the round the value came from (null for a missed week). The substitute mark is a flag next to the status. `puzzleId` = the puzzle of that cell (organiser only - never in the public view, JSON or API); `makeUpForWeekId` = set when the value came from a make-up counted for this week.
 */
readonly final class LeagueWeekCell
{
    public function __construct(
        public LeagueCellStatus $status,
        public null|int $value = null,
        public bool $dropped = false,
        public bool $playedTwice = false,
        public bool $withSubstitute = false,
        public null|string $roundId = null,
        public null|string $puzzleId = null,
        public null|string $makeUpForWeekId = null,
    ) {
    }
}
