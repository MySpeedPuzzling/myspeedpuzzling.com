<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The lock of an event's stage and slides (docs/features/online-competitions/venue-parts.md §3 "Rules and edge cases"):
 * every write of `online_stage` and `online_slide` of one event is serialized by it (LockUntilCommittedMiddleware, held
 * until the commit) - two hosts clicking at once see one win and the other refused with the new number, a stage is
 * made once per day, and slide positions never collide. One key per event: its slides belong to the event, its stages
 * to its days.
 */
final readonly class StageLock
{
    public static function key(string $competitionId): string
    {
        return 'online-stage:' . strtolower($competitionId);
    }
}
