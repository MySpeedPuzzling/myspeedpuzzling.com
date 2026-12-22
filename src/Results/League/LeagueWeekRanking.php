<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * One date of the table of everybody (side-tables.md, `?round=`): who came where among everybody that day and what it
 * was worth. Hidden teams are ranked and then left out - the places stay.
 */
readonly final class LeagueWeekRanking
{
    /**
     * @param list<LeagueWeekRankingRow> $rows by place
     */
    public function __construct(
        public string $weekId,
        public int $position,
        public array $rows,
    ) {
    }
}
