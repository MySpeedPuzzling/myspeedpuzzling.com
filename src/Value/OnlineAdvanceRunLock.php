<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The lock key (SerializedByLock) of one run of a solve recorded in advance (docs/features/online-competitions/
 * venue-parts.md §7): its phone's events and pictures arrive every few seconds for hours and wait for nobody but this run's
 * own steps - never for the whole event (CompetitionParticipantsLock).
 *
 * The order is always the event's key, then this one (SerializedByLocks): start, send, the hosts' decision, another try and
 * the drop hold both; events and pictures hold only this one and ask for no other. An accepted run takes no event any
 * more, so the release needs the event's key alone.
 */
final readonly class OnlineAdvanceRunLock
{
    public static function key(string $runId): string
    {
        return 'online-advance-run-' . strtolower($runId);
    }
}
