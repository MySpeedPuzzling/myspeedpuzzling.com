<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * The award lines (LeagueRules showVsExpected / showMostImproved) - empty lists when off.
 */
readonly final class LeagueAwards
{
    /**
     * @param list<LeagueAward> $fastestAgainstExpected the best per division
     * @param list<LeagueAward> $mostImproved the top 3 per division
     */
    public function __construct(
        public array $fastestAgainstExpected = [],
        public array $mostImproved = [],
    ) {
    }
}
