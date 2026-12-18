<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueRoster;

use DateTimeImmutable;

/**
 * A round of a league's week, as the roster import offers it - one row per league division it is mapped to.
 */
readonly final class LeagueRosterRound
{
    public function __construct(
        public string $id,
        public string $name,
        public DateTimeImmutable $startsAt,
        /** ISO day of the week in the round's own zone (1 = Monday) - null while its day is not known yet (RoundDay) */
        public null|int $weekday,
        public null|string $divisionId,
        public bool $makeUp,
        public int $week,
        /** The place the night is played at (one event holding several places, J16) - null = the event is the place */
        public null|string $place = null,
        /** The side playing that night (the place's side) */
        public null|string $sideId = null,
        /** A result is recorded in it - the night is over for a late sign-up (LeagueRosterPlanner) */
        public bool $recorded = false,
        /** The start clock-driven things read: the last day of its week while its day is not known yet (RoundDay) */
        public null|DateTimeImmutable $latestStartsAt = null,
    ) {
    }
}
