<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Value\EventAsKnown;
use SpeedPuzzling\Web\Value\EventChange;

/**
 * An event somebody is going to as it is now, beside what they know of it (docs/features/event-changed.md)
 */
readonly final class EventOfPersonNow
{
    /**
     * @param array<string, RoundOfPersonNow> $rounds theirs, by id, the earliest first
     * @param null|DateTimeImmutable $endsAt the last moment anything of it is known to happen
     * @param null|string $toldId the EventAsTold, if there is one
     * @param null|EventAsKnown $known null = what is now is what they know
     * @param bool $isWaiting changes of it wait to be told
     * @param list<EventChange> $changes what the last notice was about
     */
    public function __construct(
        public string $playerId,
        public string $participantId,
        public string $competitionId,
        public DateTimeZone $zone,
        public EventAsKnown $now,
        public array $rounds,
        public null|DateTimeImmutable $endsAt,
        public null|string $toldId,
        public null|EventAsKnown $known,
        public bool $isWaiting,
        public array $changes,
    ) {
    }
}
