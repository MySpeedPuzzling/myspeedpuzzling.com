<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * The names of one list may be shown to everybody - until then its lines are the organisers' alone -, or not any more.
 */
readonly final class ShowRankingImportedNames implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $importId,
        public bool $shown,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
