<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * A person known by name is this MySpeedPuzzling player. Has the player a person in the ranking already, the two become one.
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
