<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\League\LeagueEntrantSource;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Adds a team to a league. Its division is required once the league has divisions; each ticket (external id) is unique per league, case and outer spaces ignored.
 */
readonly final class AddLeagueEntrant implements SerializedByLock
{
    /**
     * @param list<string> $externalIds the team's tickets
     */
    public function __construct(
        public UuidInterface $entrantId,
        public string $leagueId,
        public string $name,
        public null|string $divisionId = null,
        public null|string $groupId = null,
        public array $externalIds = [],
        public LeagueEntrantSource $source = LeagueEntrantSource::Manual,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
