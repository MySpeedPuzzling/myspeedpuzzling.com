<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;

/**
 * "Put both pictures back" on a puzzle's history (docs/features/puzzle-pictures.md): undoes a line that changed the main
 * picture and the box picture at once - the main one comes back, and so does the box picture, or none if there was none.
 */
readonly final class PutBothPicturesBack implements SerializedByLock
{
    public function __construct(
        public string $puzzleId,
        // The decision log's row that changed them (PuzzleHistoryEntry::$decisionId)
        public string $decisionId,
        public string $moderatorId,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleRecordVersion::lockKey($this->puzzleId);
    }
}
