<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\League\LeagueNamedItem;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * The whole list of a league's sides in their order (existing ones by id, new ones without). A side going away leaves its teams without a side.
 */
readonly final class SetLeagueGroups implements SerializedByLock
{
    /**
     * @param list<LeagueNamedItem> $groups
     */
    public function __construct(
        public string $leagueId,
        public array $groups,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
