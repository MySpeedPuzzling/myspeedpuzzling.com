<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Somebody taken out of the lists of a ranking may be in them again - their lines come with the next one.
 */
readonly final class BringBackRankingPerson implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $takenOutId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
