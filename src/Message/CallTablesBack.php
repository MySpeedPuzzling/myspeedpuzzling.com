<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * A host's "Call tables back" (venue-parts.md §4 "Moderation" 5): every open table of the lounge closes 30 s later, a
 * countdown on its pages. Logged. Under the lounge's lock.
 */
readonly final class CallTablesBack implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $hostPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
