<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Lets a player manage one league (docs/features/leagues/managers.md). Only the home's team may (`actingPlayerId`, checked
 * by the handler) - a manager never adds another. Answers with a LeagueManagerAddition.
 */
readonly final class AddLeagueManager implements SerializedByLock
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
