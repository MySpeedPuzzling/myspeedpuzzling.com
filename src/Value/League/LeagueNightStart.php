<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use DateTimeImmutable;

/**
 * A night's new start as typed on the league's weeks page (LeagueNightStarts): the instant (UTC) in the night's own
 * time zone, and whether its time is known - a day without a time is noon of that day there, as everywhere
 * (CompetitionRound::$startTimeKnown).
 */
final readonly class LeagueNightStart
{
    public function __construct(
        public string $roundId,
        public DateTimeImmutable $startsAt,
        public bool $timeKnown,
        // false = its day is still not known: $startsAt is its week's first day (RoundDay)
        public bool $dayKnown = true,
    ) {
    }
}
