<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;

/**
 * "Picture is fine" on "Puzzles needing improvement" (docs/features/puzzles-needing-improvement.md "Check the
 * picture"): a moderator says the picture the image pipeline marks as maybe not the puzzle's does show the puzzle -
 * locked per puzzle like every change of its record.
 */
readonly final class ConfirmPuzzlePicture implements SerializedByLock
{
    public function __construct(
        public string $puzzleId,
        public string $moderatorId,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleRecordVersion::lockKey($this->puzzleId);
    }
}
