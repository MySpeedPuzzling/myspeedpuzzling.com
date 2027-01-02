<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Somebody else's stopwatch that the player follows on their own phone (StopwatchKind::Together), for the row on their shelf
 */
readonly final class JoinedStopwatch
{
    public function __construct(
        public StopwatchDetail $stopwatch,
        public string $ownerName,
        // On its list besides the player and its owner. Not named here: only the page of the stopwatch asks whom the player may see
        public int $othersCount,
    ) {
    }
}
