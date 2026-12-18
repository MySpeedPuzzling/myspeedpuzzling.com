<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * An import and its lines of points out of a ranking.
 */
readonly final class RemoveRankingImport implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $importId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
