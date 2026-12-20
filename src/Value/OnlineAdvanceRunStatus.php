<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where a run of a solve recorded in advance stands (docs/features/online-competitions/venue-parts.md §7). A run left
 * without Done is no state of its own: it is `running` past its end (OnlineAdvanceRun::hasRunOut()), so nothing has to
 * run at that moment.
 */
enum OnlineAdvanceRunStatus: string
{
    // The code is made, the box is being photographed - no try yet
    case Prepared = 'prepared';
    case Running = 'running';
    case Sent = 'sent';
    // Held until the round is over, then an official result (releasedAt)
    case Accepted = 'accepted';
    case Refused = 'refused';
    // A host dropped a run without Done: the person may solve the round live
    case Dropped = 'dropped';

    public function isDecided(): bool
    {
        return $this === self::Accepted || $this === self::Refused || $this === self::Dropped;
    }
}
