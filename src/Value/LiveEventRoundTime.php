<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One round of an event "Your event is live" can tell the time of (docs/features/live-event-shortcut.md "When it
 * starts"): its start as a Unix timestamp - the stopwatch's when it counts down or runs, else the scheduled one - the
 * zone its day is read in and its time limit. Kept in the cached candidate (LiveEventCandidate), so instants only.
 */
readonly final class LiveEventRoundTime
{
    public function __construct(
        public int $startsAt,
        public string $zone,
        public null|int $minutesLimit,
    ) {
    }
}
