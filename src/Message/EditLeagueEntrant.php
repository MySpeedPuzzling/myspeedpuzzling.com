<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Name, division, side and ticket of a league team - the same checks as AddLeagueEntrant.
 */
readonly final class EditLeagueEntrant implements SerializedByLock
{
    public function __construct(
        public string $entrantId,
        public string $leagueId,
        public string $name,
        public null|string $divisionId = null,
        public null|string $groupId = null,
        public null|string $externalId = null,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
