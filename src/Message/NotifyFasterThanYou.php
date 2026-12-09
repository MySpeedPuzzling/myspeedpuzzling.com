<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Someone was faster than you" for one finish (docs/features/home-feed/phase-3-reactions-share.md "FasterThanYou"),
 * dispatched by the live feed writer with a 60-minute delay. Carries the time and the puzzle AS FINISHED: the handler
 * sends nothing when the result was edited, deleted or marked in the meantime.
 */
readonly final class NotifyFasterThanYou
{
    public function __construct(
        public string $solvingTimeId,
        public int $seconds,
        public string $puzzleId,
    ) {
    }
}
