<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One Finished tap as the finish rule reads it (OnlineFinishRule, docs/features/online-competitions/venue.md §4): which
 * device made it, its moment on the synced clock, when the server got it (null: not there yet - a tap still in this
 * device's outbox, compete_flow.js finishOf()), and whether it was taken back - "I tapped by mistake" (`undone`) or
 * "Keep puzzling" (`continued`), on whichever device.
 */
final readonly class OnlineFinishTap
{
    public function __construct(
        public string $eventId,
        public string $deviceId,
        public int $momentMs,
        public null|int $arrivalMs,
        public bool $undone = false,
        public bool $continued = false,
    ) {
    }
}
