<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Two people of a ranking are one: the lines of the second go to the first. Refused for two accounts and for two people of
 * the same event (RankingPeopleNotOne).
 */
readonly final class MergeRankingPeople implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $keptPersonId,
        public string $mergedPersonId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
