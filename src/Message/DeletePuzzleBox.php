<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;

/**
 * These puzzles are not one box after all. Only the box goes - the puzzles, results and collections stay as they are.
 */
readonly final class DeletePuzzleBox implements SerializedByLock
{
    public function __construct(
        public string $boxId,
        public string $moderatorId,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
