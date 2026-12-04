<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Removes a league team and its links; the results stay on the events (shown as "Not in the league yet" again).
 */
readonly final class RemoveLeagueEntrant implements SerializedByLock
{
    public function __construct(
        public string $entrantId,
        public string $leagueId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
