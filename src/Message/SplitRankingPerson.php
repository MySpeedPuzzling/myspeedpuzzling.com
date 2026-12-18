<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * These lines are somebody else's: a person of their own.
 */
readonly final class SplitRankingPerson implements SerializedByLock
{
    /**
     * @param list<string> $pointIds
     */
    public function __construct(
        public string $leagueId,
        public string $personId,
        public array $pointIds,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
