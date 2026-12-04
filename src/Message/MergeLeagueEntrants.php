<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Merges one league team into another (the same team imported twice, two orders of one team): the links, entry
 * overrides and tickets of `from` move to `into` (where `into` already has a link of the same person, its own stays),
 * then `from` is deleted. `into` keeps its name, division and side.
 */
readonly final class MergeLeagueEntrants implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $fromEntrantId,
        public string $intoEntrantId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
