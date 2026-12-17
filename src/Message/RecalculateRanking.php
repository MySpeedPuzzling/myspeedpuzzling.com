<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Every round of a ranking counted again - after it was made or moved, and every night as the check that repairs what no
 * change announced (an event turned draft, a participant connected to an account).
 */
readonly final class RecalculateRanking implements SerializedByLock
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
