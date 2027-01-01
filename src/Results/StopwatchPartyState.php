<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What a phone that waits has to know, and nothing about anybody else
 */
readonly final class StopwatchPartyState
{
    public function __construct(
        // The one everybody is in, another one than asked for after "Back to 0:00"
        public string $stopwatchId,
        // The common start, null = nobody started it yet. It may lie a few seconds ahead
        public null|int $startsAtMs,
        // The viewer's own clock: the owner's is the stopwatch itself. null = none yet
        public null|string $ownStopwatchId,
        // Another one when something in it changed since
        public string $mark,
    ) {
    }
}
