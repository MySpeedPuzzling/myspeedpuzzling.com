<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\EventDaySource;

/**
 * The day the add/edit form offers for its event and puzzle (EventDayHint, docs/features/event-day-hint.md): a calendar
 * day (no time), the event's name for the sentence, and where the day came from (it picks the sentence)
 */
readonly final class EventDaySuggestion
{
    public function __construct(
        public DateTimeImmutable $day,
        public string $eventName,
        public EventDaySource $source,
    ) {
    }
}
