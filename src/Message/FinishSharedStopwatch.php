<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * Somebody in a stopwatch with one clock on several phones has saved its result. Sent after the result is there: the messages that add
 * one know only a player's own stopwatch
 */
readonly final class FinishSharedStopwatch
{
    public function __construct(
        public UuidInterface $stopwatchId,
        public string $userId,
        // The result, or the hidden one that waits for its moment
        public UuidInterface $timeId,
    ) {
    }
}
