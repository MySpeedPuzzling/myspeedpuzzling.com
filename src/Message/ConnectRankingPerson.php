<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * A person known by name is this MySpeedPuzzling player. Has somebody else in the
 * ranking the account already, it is refused (RankingAccountTaken) - the organiser merges the two, or not.
 */
readonly final class ConnectRankingPerson implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $personId,
        public string $playerCode,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
