<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Two people of a ranking that looked like one are two, says the organiser - nobody is asked about them again.
 */
readonly final class KeepRankingPeopleApart implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $personId,
        public string $otherPersonId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
