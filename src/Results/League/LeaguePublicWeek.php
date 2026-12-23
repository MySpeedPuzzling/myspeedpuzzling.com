<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use DateTimeImmutable;

/**
 * One week column of a division's public grid (LeaguePublicTablesBuilder): `day` = the week's own `starts_on`, else
 * the local day of its first night shown (null = not known); `counted` = its results count for the division already;
 * `playedOn` = the local day of its first regular night that has started (only for a week played but not counted).
 */
readonly final class LeaguePublicWeek
{
    public function __construct(
        public string $id,
        public int $position,
        public null|string $label,
        public null|DateTimeImmutable $day,
        public bool $counted,
        public null|DateTimeImmutable $playedOn = null,
        // false = that night's day is not known yet: $playedOn is the first day of its week ("week of …", RoundDay)
        public bool $playedOnDayKnown = true,
        // The week is more than one night, or holds back results that are out: "the results of the night" says too little
        public bool $waitsForOtherNights = false,
    ) {
    }
}
