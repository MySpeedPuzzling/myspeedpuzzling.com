<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLinkVia;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * "Link N partners to their teams": people who played in a league team's pairs without being linked to it. Who belongs
 * where is read again under the league's lock (LeagueUnlinkedPartners), each is linked by LinkLeagueParticipant in one
 * transaction. Handled result: LinkedLeaguePartners.
 */
readonly final class LinkLeaguePartners implements SerializedByLock
{
    /**
     * @param null|list<array{participantId: string, entrantId: string}> $chosen only these, as the organiser saw them
     *        (somebody who makes a pair three people too); null = everybody who belongs clearly to one team
     * @param bool $substitute stand-ins - they count for the team without being its regular partner
     */
    public function __construct(
        public string $leagueId,
        public null|string $actingPlayerId = null,
        public null|array $chosen = null,
        public bool $substitute = false,
        public bool $dryRun = false,
        public LeagueLinkVia $via = LeagueLinkVia::Organiser,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
