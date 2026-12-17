<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzlePictureCheck;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;

/**
 * "Picture is fine" on "Puzzles needing improvement" (docs/features/puzzles-needing-improvement.md "Picture is
 * fine"): a moderator says the image pipeline's mark is wrong - the picture does show the puzzle, or it is big enough
 * (PuzzlePictureCheck). Locked per puzzle like every change of its record.
 */
readonly final class ConfirmPuzzlePicture implements SerializedByLock
{
    public function __construct(
        public string $puzzleId,
        public string $moderatorId,
        public PuzzlePictureCheck $check,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleRecordVersion::lockKey($this->puzzleId);
    }
}
