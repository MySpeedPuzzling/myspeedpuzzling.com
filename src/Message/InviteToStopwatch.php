<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Tells somebody on the list of a stopwatch that its owner wants to puzzle with them. By their row, not by the stopwatch: "Back to
 * 0:00" in between takes the row along to another one
 */
readonly final class InviteToStopwatch
{
    public function __construct(
        public string $personId,
    ) {
    }
}
