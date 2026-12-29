<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;

/**
 * "Take it back": the player who suggested a change no longer wants it. Locked per puzzle like its review - only one of
 * them passes the "still pending" check.
 */
readonly final class WithdrawPuzzleChangeRequest implements SerializedByLock
{
    public function __construct(
        public string $changeRequestId,
        // The change request's puzzle - the lock key (the handler checks)
        public string $puzzleId,
        public string $playerId,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleRecordVersion::lockKey($this->puzzleId);
    }
}
