<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * By the code, or by being on the list
 */
readonly final class JoinStopwatch
{
    public function __construct(
        public UuidInterface $stopwatchId,
        public string $userId,
        // StopwatchJoinCode::hashOf(), never the code itself: a message can end up in a log. Null: the owner put them on the list
        public null|string $codeHash = null,
    ) {
    }
}
