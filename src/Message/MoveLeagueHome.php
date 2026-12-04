<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Puts a league under another home (exactly one: a series or an organization). `actingPlayerId` null = the internal API; otherwise the player must be able to edit the new home (or be an admin). Its rounds stay where they are - a round outside the new home gets the organiser's warning.
 */
readonly final class MoveLeagueHome implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public null|string $seriesId,
        public null|string $organizationId,
        public null|string $actingPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
