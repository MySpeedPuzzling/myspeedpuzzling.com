<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;

/**
 * A moderator says that these puzzles share a barcode but each comes in a box of its own (PuzzleBoxSeparation).
 */
readonly final class ConfirmSeparatePuzzleBoxes implements SerializedByLock
{
    /**
     * @param list<string> $puzzleIds
     */
    public function __construct(
        public UuidInterface $separationId,
        public string $moderatorId,
        public array $puzzleIds,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
