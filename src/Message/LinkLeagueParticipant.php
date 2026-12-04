<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\League\LeagueLinkVia;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Links a participant of an event in the league to a league team (`substitute`: a stand-in who still counts for the team). One link per participant per league: a link to another team is replaced; a refused pair becomes a link.
 */
readonly final class LinkLeagueParticipant implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $participantId,
        public string $entrantId,
        public bool $substitute = false,
        public LeagueLinkVia $via = LeagueLinkVia::Organiser,
        public null|string $actingPlayerId = null,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
