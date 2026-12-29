<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;

/**
 * The daily check of the suggested changes of boxes, next to CloseOutdatedPuzzleRequests - a message of its own for the
 * lock. The handler returns how many it closed.
 */
readonly final class CloseOutdatedPuzzleBoxChangeRequests implements SerializedByLock
{
    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
