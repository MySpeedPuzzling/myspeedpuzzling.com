<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Takes a player's rights to a league back, at once - also their right to the results of its rounds. Only the home's team may
 * (`actingPlayerId`, checked by the handler). Results they entered stay.
 */
readonly final class RemoveLeagueManager implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $playerId,
        public string $actingPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
