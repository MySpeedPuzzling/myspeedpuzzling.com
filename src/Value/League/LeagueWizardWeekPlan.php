<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use DateTimeImmutable;

/**
 * One week the league wizard creates (SetUpLeagueWizardPlaces): its first day and its nights - each a round the same
 * message creates, for a division named as the wizard's list names it (null = the league has no divisions). The
 * handler turns the names into the divisions' ids once they exist.
 */
final readonly class LeagueWizardWeekPlan
{
    /**
     * @param list<array{roundId: string, division: null|string}> $rounds
     */
    public function __construct(
        public DateTimeImmutable $startsOn,
        public array $rounds,
    ) {
    }
}
