<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Every imported line of one person out of a ranking - somebody does not want to be in it. Remembered (LeagueRankingTakenOut):
 * the next list with them in it leaves them out.
 */
readonly final class RemoveRankingImportedPoints implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $personId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
