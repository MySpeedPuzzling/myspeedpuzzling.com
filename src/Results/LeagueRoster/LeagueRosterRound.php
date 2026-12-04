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
        /** ISO day of the week in the round's own zone (1 = Monday) */
        public int $weekday,
        public null|string $divisionId,
        public bool $makeUp,
        public int $week,
    ) {
    }
}
