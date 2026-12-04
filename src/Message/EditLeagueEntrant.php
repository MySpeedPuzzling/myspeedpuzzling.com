<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Name, division, side and tickets of a league team - the same checks as AddLeagueEntrant; `externalIds` is the whole
 * list (tickets left out are deleted). A new division is refused when one of the team's people would then be linked to
 * two teams of that division.
 */
readonly final class EditLeagueEntrant implements SerializedByLock
{
    /**
     * @param list<string> $externalIds the team's tickets - the whole list
     */
    public function __construct(
        public string $entrantId,
        public string $leagueId,
        public string $name,
        public null|string $divisionId = null,
        public null|string $groupId = null,
        public array $externalIds = [],
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
