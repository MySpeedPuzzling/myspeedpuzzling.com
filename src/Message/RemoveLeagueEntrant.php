<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Removes a league team; the results stay on the events. A team with a ticket is kept as removed (a tombstone: links
 * and tickets stay, a re-import does not bring it back, RestoreLeagueEntrant undoes it); one without is deleted with
 * its links.
 */
readonly final class RemoveLeagueEntrant implements SerializedByLock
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
