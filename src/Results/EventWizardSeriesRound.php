<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * One round of a series' date as the series pages for organisers read it (GetEventWizardSeries::editions()): the
 * wizard's Review, the "Add the next dates" prefill and the series management page's "Rounds & times"
 */
readonly final class EventWizardSeriesRound
{
    public function __construct(
        public string $id,
        public string $name,
        public DateTimeImmutable $startsAt,
        public null|string $timezone,
        public RoundCategory $category,
        public null|int $teamSize,
        public null|int $minutesLimit,
        // false = only the day is known (CompetitionRound::$startTimeKnown)
        public bool $startTimeKnown,
        // false = played on one of the 7 days from $startsAt, which one is not known yet (RoundDay)
        public bool $dayKnown = true,
    ) {
    }
}
