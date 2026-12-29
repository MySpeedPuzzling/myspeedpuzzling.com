<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;

readonly final class DeclinePuzzleBoxChangeRequest implements SerializedByLock
{
    public function __construct(
        public string $changeRequestId,
        public string $moderatorId,
        // Shown to the player who suggested it
        public string $reason,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
