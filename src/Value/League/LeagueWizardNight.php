<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use DateTimeImmutable;

/**
 * One night of the league wizard's calendar (LeagueWizardSeason): the place (its index in the wizard's list), the week
 * (1-based), the local day and the start instant (UTC).
 */
final readonly class LeagueWizardNight
{
    public function __construct(
        public int $place,
        public int $week,
        public DateTimeImmutable $day,
        public DateTimeImmutable $startsAt,
        // false = a place whose day changes, no day picked for this week: $day is the week's first day (RoundDay)
        public bool $dayKnown = true,
    ) {
    }
}
