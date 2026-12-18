<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;

/**
 * A moment on an organiser page, written as the head of its round writes it: the day, the 24-hour time and the zone named
 * ("Wed, 30 Dec 2026, 18:40 (Chicago Time)"). A round's start of which only the day is known ($timeKnown = false,
 * CompetitionRound::$startTimeKnown) is the day alone. Twig: organizer_moment(). Players' pages and e-mails:
 * ZonedDateTimeFormatter. A day not known yet ($dayKnown = false, RoundDay) is its week: RoundWeekOf.
 */
readonly final class OrganizerMoment
{
    public function __construct(
        private EventsPageDates $dates,
        private ZonedDateTimeFormatter $zones,
        private RoundWeekOf $weekOf,
    ) {
    }

    /**
     * $dayKnown = false: a round whose day is not known yet (RoundDay) - "Week of 18 Jan 2027, 18:30 (Chicago Time)"
     */
    public function format(DateTimeImmutable $moment, string $timezone, bool $assumed = false, bool $timeKnown = true, bool $dayKnown = true): string
    {
        $day = $dayKnown ? $this->dates->format($moment->setTimezone(new DateTimeZone($timezone)), 'yMMMEd') : $this->weekOf->format($moment, $timezone);

        if ($timeKnown === false) {
            return $day;
        }

        return sprintf(
            '%s, %s (%s)',
            $day,
            $this->dates->time($moment, $timezone),
            $this->zones->timezoneName($timezone, $assumed),
        );
    }
}
