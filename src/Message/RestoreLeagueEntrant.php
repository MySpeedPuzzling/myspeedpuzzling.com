<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Brings a removed league team back (its links and tickets were kept) - refused when one of its people is linked to
 * another team of its division since.
 */
readonly final class RestoreLeagueEntrant implements SerializedByLock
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
