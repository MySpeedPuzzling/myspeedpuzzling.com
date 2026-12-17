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
 * ZonedDateTimeFormatter.
 */
readonly final class OrganizerMoment
{
    public function __construct(
        private EventsPageDates $dates,
        private ZonedDateTimeFormatter $zones,
    ) {
    }

    public function format(DateTimeImmutable $moment, string $timezone, bool $assumed = false, bool $timeKnown = true): string
    {
        $day = $this->dates->format($moment->setTimezone(new DateTimeZone($timezone)), 'yMMMEd');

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
