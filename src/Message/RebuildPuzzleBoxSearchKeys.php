<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;

/**
 * Builds the search key of every box again (RebuildPuzzleSearchKeysConsoleCommand). The handler returns the ids of the boxes
 * whose key was wrong - one from before the other names is only completed.
 */
readonly final class RebuildPuzzleBoxSearchKeys implements SerializedByLock
{
    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
