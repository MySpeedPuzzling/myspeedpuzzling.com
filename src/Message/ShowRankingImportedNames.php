<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * The organiser confirms that the imported names may be shown to everybody - until then no imported line is public.
 */
readonly final class ShowRankingImportedNames implements SerializedByLock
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
