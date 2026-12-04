<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use DateTimeImmutable;

/**
 * A league wizard night whose local start does not exist, or happens twice, at its place - a clock change on that day
 * (LeagueWizardSeason::nights()). Said on the place's start time, nothing written.
 */
final class LeagueWizardNightTimeRefused extends \Exception
{
    public function __construct(
        public readonly int $place,
        public readonly DateTimeImmutable $day,
    ) {
        parent::__construct(sprintf('Place %d: its start time does not exist exactly once on %s.', $place, $day->format('Y-m-d')));
    }
}
