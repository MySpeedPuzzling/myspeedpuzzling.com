<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * How the public page calls a person (two people of one name: "Anna K., Brno"); null = as recorded.
 */
readonly final class NameRankingPerson implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $personId,
        public null|string $shownName,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
