<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;

/**
 * "Use as the box picture" on a puzzle's history (docs/features/puzzle-pictures.md): a picture the puzzle had before - its
 * main one, or its box picture - becomes its box picture.
 */
readonly final class UseEarlierPictureAsBoxPicture implements SerializedByLock
{
    public function __construct(
        public string $puzzleId,
        // The decision log's row that replaced the picture (PuzzleHistoryEntry::$decisionId)
        public string $decisionId,
        public string $moderatorId,
        // The box picture that line replaced, not the main one
        public bool $wasBoxPicture = false,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleRecordVersion::lockKey($this->puzzleId);
    }
}
