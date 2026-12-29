<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Value\OccurrenceDates;

/**
 * How many days lie between an event's first and last round - an event of a whole season (a league's) may last that long
 * (CompetitionFormData::validateDates()). Days are read in each round's zone; a round whose day is not known yet reaches
 * to the end of its week (RoundDay).
 */
readonly final class EventRoundsSpan
{
    public function __construct(
        private CompetitionRoundRepository $roundRepository,
    ) {
    }

    public function daysOf(Competition $competition): int
    {
        $days = [];

        foreach ($this->roundRepository->ofCompetition($competition) as $round) {
            $zone = $round->displayTimezone();
            $days[] = OccurrenceDates::localDay($round->startsAt, $zone);
            $days[] = OccurrenceDates::localDay($round->latestStartsAt(), $zone);
        }

        return $days === [] ? 0 : (int) min($days)->diff(max($days))->days;
    }
}
