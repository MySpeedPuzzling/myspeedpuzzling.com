<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * A host's "Close" of one table on the moderation page (F3, venue-parts.md §4 "As built: F3"): it closes at once - its
 * pages see it closed and go back to the hall, nothing else (no reason, nobody named). Logged. Under the lounge's lock.
 */
readonly final class CloseOnlineTable implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $tableId,
        public string $hostPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
