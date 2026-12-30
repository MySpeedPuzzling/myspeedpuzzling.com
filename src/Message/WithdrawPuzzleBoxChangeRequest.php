<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;

/**
 * "Take it back" - the player's own suggestion about a box, while it waits.
 */
readonly final class WithdrawPuzzleBoxChangeRequest implements SerializedByLock
{
    public function __construct(
        public string $changeRequestId,
        public string $playerId,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
