<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * What a scoring mode's total() sees of one team (J20) - an object, so a later input (e.g. a bonus) needs no signature
 * change. `keptValues` = the week values that count (LeagueCountPolicy, CountBest::select()); `played` = the weeks the
 * team has a score in (participation points); `counted` / `counting` = the division's weeks counted so far / that count
 * at all; `required` = how many weeks count now (LeagueCountPolicy::required()).
 */
readonly final class LeagueTotalContext
{
    /**
     * @param list<int> $keptValues
     */
    public function __construct(
        public array $keptValues,
        public int $played,
        public int $counted,
        public int $counting,
        public int $required,
    ) {
    }
}
