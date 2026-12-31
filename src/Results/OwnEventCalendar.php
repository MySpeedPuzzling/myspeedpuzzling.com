<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * "Add to my calendar" for somebody going to an event
 */
readonly final class OwnEventCalendar
{
    public function __construct(
        public string $competitionId,
        public string $eventName,
        /** @var non-empty-list<CalendarEntry> */
        public array $entries,
        /** An iPhone's own calendar takes the file with one tap: nothing to choose */
        public bool $isOneTap,
    ) {
    }
}
