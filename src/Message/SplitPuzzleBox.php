<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;

/**
 * One box turned out to be two: the named puzzles move into a new one, with their labels.
 */
readonly final class SplitPuzzleBox implements SerializedByLock
{
    /**
     * @param list<string> $puzzleIds
     */
    public function __construct(
        public string $boxId,
        public UuidInterface $newBoxId,
        public string $moderatorId,
        public string $newName,
        public array $puzzleIds,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
