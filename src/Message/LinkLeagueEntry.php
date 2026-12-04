<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * The organiser's override for ONE entry of a league round (LeagueEntryLink): it counts for `entrantId` (a one-off
 * substitute, a team row without people), or - null - is not in this league; `weekId` = the week a make-up entry counts
 * for (null = its round's week). `clear` removes the override (the entry is read by the usual rules again).
 */
readonly final class LinkLeagueEntry implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public RoundEntryRef $entry,
        public null|string $entrantId,
        public bool $substitute = false,
        public null|string $weekId = null,
        public bool $clear = false,
        public null|string $actingPlayerId = null,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
