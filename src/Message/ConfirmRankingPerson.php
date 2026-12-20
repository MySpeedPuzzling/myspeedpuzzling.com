<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * All the lines joined by the name alone are this person's, says the organiser - nobody is asked again.
 */
readonly final class ConfirmRankingPerson implements SerializedByLock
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
