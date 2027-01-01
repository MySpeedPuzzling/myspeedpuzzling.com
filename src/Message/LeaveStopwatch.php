<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * After joining, or "Not with me" before it
 */
readonly final class LeaveStopwatch
{
    public function __construct(
        public UuidInterface $stopwatchId,
        public string $userId,
    ) {
    }
}
