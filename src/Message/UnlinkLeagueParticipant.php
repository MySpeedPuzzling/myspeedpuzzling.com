<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\League\LeagueLinkVia;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * "Not this team": removes the participant's explicit link to the team; when there is none (the link was derived - same ticket, same MSP player), writes a `refused` link that vetoes it.
 */
readonly final class UnlinkLeagueParticipant implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $participantId,
        public string $entrantId,
        public LeagueLinkVia $via = LeagueLinkVia::Organiser,
        public null|string $actingPlayerId = null,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
