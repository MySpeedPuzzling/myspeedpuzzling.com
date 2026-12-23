<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * An event with nights in a league and how many divisions the event itself has (GetLeagueEventDivisionCounts).
 */
readonly final class LeagueEventDivisionsCount
{
    public function __construct(
        public string $competitionId,
        public string $competitionName,
        public int $divisions,
    ) {
    }
}
