<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Show it as not a first try" - a first try of the puzzle was saved meanwhile, so the release was refused. Its tracker
 * only; the caller shows it at once afterwards (ReleaseHiddenResult, a dispatch of its own).
 */
readonly final class ShowHiddenResultAsNotFirstTry implements SerializedByLock
{
    public function __construct(
        public string $hiddenResultId,
        public string $playerId,
    ) {
    }

    public function lockKey(): string
    {
        return SaveHiddenResult::lockKeyOf($this->hiddenResultId);
    }
}
