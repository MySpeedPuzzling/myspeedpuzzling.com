<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * What a reminder says of the round, or of an event without one, as it is now (docs/features/event-reminders.md)
 */
readonly final class EventReminderFacts
{
    /**
     * @param null|DateTimeImmutable $startsAt null = the time of day is not known
     * @param null|string $table the name of their table, or its number
     */
    public function __construct(
        public null|DateTimeImmutable $day,
        public null|DateTimeImmutable $startsAt,
        public string $timezone,
        public null|string $table,
        public bool $isOnline,
    ) {
    }

    /**
     * People of an online event sit in many time zones: the event's clock would mislead them
     */
    public function saysTheTime(): bool
    {
        return $this->startsAt !== null && $this->isOnline === false;
    }
}
