<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Takes a league's public page off (404 on the public addresses; the organiser keeps the preview).
 */
readonly final class UnpublishLeague implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
