<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeagueValueFormat;

/**
 * One division's table (`divisionId` null = the league has no divisions). `provisional` = fewer weeks counted than weeks that count; `weeksCounted` is this division's (LeagueInput::isCounted()). `format` = the unit of every week value and total in it (the scoring mode's).
 */
readonly final class LeagueTable
{
    /**
     * @param list<LeagueRow> $rows ranked rows first, then the unranked ones
     * @param list<string> $countedWeekIds the weeks counted for this division so far (LeagueInput::isCounted()), in week order
     * @param list<string> $seasonWeekIds the counting weeks of this division's season (`weeksCounting` of them), in week order
     */
    public function __construct(
        public null|string $divisionId,
        public bool $provisional,
        public int $weeksCounted,
        public int $weeksCounting,
        public array $rows,
        public LeagueValueFormat $format = LeagueValueFormat::Seconds,
        public array $countedWeekIds = [],
        public array $seasonWeekIds = [],
    ) {
    }
}
