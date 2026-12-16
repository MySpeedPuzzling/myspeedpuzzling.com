<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Makes the league's puzzle plan (docs/features/leagues/puzzle-plan.md "The algorithm"): fills the empty places and
 * changes nothing else. With `$shuffle` the nights to come are planned anew first - except the places picked by hand
 * (unless `$alsoByHand`). The same seed over the same league gives the same plan. Writes the plan only - never a night,
 * never a result.
 */
readonly final class PlanLeaguePuzzles implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public int $seed,
        public bool $shuffle = false,
        public bool $alsoByHand = false,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
