<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\GeneratedRoundName;

/**
 * One line of somebody's calendar: a round of theirs, or the whole event (docs/features/event-calendar.md)
 */
readonly final class CalendarEntry
{
    public function __construct(
        /** The same person's same round is the same entry however often they add it */
        public string $uid,
        public string $title,
        /** Null for the whole event */
        public null|string $roundName,
        public null|GeneratedRoundName $roundGeneratedName,
        /** Null: the time is not known (yet), the entry takes whole days */
        public null|DateTimeImmutable $startsAt,
        /** Null: nobody said how long it takes */
        public null|DateTimeImmutable $endsAt,
        /** The day and the clock of the place with its zone, as the event's page says it - null with $startsAt */
        public null|string $when,
        /** The days by the calendar of the event, both included */
        public DateTimeImmutable $firstDay,
        public DateTimeImmutable $lastDay,
        public string $timezone,
        public null|string $place,
        /** @var list<string> */
        public array $lines,
        public string $url,
    ) {
    }
}
