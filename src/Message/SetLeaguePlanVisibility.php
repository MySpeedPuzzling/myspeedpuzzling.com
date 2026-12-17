<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;
use SpeedPuzzling\Web\Value\League\LeaguePlanVisibility;

/**
 * Who sees the league's puzzle plan (docs/features/leagues/puzzle-plan.md "Who sees the plan").
 */
readonly final class SetLeaguePlanVisibility implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public LeaguePlanVisibility $visibility,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
