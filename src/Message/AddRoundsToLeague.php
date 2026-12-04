<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\League\LeagueRoundToAdd;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Adds rounds to a league's weeks ("Add these nights to my league"): each into the week named, or - week null - into the week whose start covers the round's local day (starts_on ≤ day < starts_on + 7), else into a new week starting that day, placed by date. The same checks as SetLeagueWeeks for rounds new to the league; a round already mapped for the same league division is refused.
 */
readonly final class AddRoundsToLeague implements SerializedByLock
{
    /**
     * @param list<LeagueRoundToAdd> $rounds
     */
    public function __construct(
        public string $leagueId,
        public array $rounds,
        public null|string $actingPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
