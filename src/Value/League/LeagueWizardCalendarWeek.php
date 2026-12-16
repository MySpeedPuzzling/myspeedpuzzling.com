<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use DateTimeImmutable;

/**
 * Seven days of the league wizard's season (LeagueWizardSeason::calendar()): week N of the league, or a week without
 * puzzling (`week` null) - the played weeks are numbered without a gap.
 */
final readonly class LeagueWizardCalendarWeek
{
    public function __construct(
        public DateTimeImmutable $startsOn,
        public null|int $week,
    ) {
    }
}
