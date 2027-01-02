<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What became of a tap on a clock several phones share (SharedStopwatchClock)
 */
enum StopwatchTapOutcome: string
{
    case Counted = 'counted';
    // Sent again, its answer was lost
    case Known = 'known';
    // Two at the same moment: the other one counted, and the clock goes by the earlier moment of this one
    case Earlier = 'earlier';
    // The clock has gone another way meanwhile. No error: the phone takes the clock of the answer
    case NotCounted = 'not_counted';

    public function hasChangedTheClock(): bool
    {
        return $this === self::Counted || $this === self::Earlier;
    }
}
