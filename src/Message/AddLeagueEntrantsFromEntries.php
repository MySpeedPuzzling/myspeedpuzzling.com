<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\League\LeagueEntrantFromEntry;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * "Add as a new team" (one or in bulk per division): a team per entry, named by the organiser; the entry's people are
 * linked to it, or - a team row without people - the entry itself is (an entry override). Refused when one of the
 * people is linked to another team of the same division already.
 */
readonly final class AddLeagueEntrantsFromEntries implements SerializedByLock
{
    /**
     * @param list<LeagueEntrantFromEntry> $teams
     */
    public function __construct(
        public string $leagueId,
        public array $teams,
        public null|string $actingPlayerId = null,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
