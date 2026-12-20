<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * When people of an event were on their pages (OnlinePresence::lastSeenOfPeople()), with the event's signs of life their
 * silence is measured by - read together
 */
final readonly class OnlinePeopleSeen
{
    public function __construct(
        public OnlineEventSigns $signs = new OnlineEventSigns(),
        /** @var array<string, array{lastMs: int, gap: null|array{int, int}}> by lower-case participant id - nobody without a beat */
        public array $people = [],
    ) {
    }
}
