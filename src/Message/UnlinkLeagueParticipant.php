<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\League\LeagueLinkVia;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * "Not this team": always ends in a `refused` link for the pair - an explicit link turns into one, a derived link (same ticket, same MSP player) gets one - so nothing derives the pair again. Linking the pair lifts it.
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
