<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Deletes a league with its divisions, sides, weeks, week rounds, teams and links (cascades) - the events and their results stay as they are.
 */
readonly final class DeleteLeague implements SerializedByLock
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
