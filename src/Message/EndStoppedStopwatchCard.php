<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Two hours after a Stop the iPhone's card goes (Android takes it away by itself) - sent with a delay, and nothing happens when
 * the stopwatch was continued or saved meanwhile
 */
readonly final class EndStoppedStopwatchCard
{
    public function __construct(
        public string $stopwatchId,
        public int $revision,
    ) {
    }
}
