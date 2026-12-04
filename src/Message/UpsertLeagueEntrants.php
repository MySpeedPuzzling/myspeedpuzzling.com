<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\League\LeagueEntrantSource;
use SpeedPuzzling\Web\Value\League\LeagueEntrantUpsert;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Teams by ticket, in bulk (a roster import, the internal API): a row whose tickets no team holds creates a team; a row
 * matching one team gives it the new name when it changed and its new tickets - its division and side are filled only
 * when it has none (the organiser's choice is never cleared). A row matching a removed team or two teams is skipped and
 * reported in the handler's LeagueEntrantsUpserted.
 */
readonly final class UpsertLeagueEntrants implements SerializedByLock
{
    /**
     * @param list<LeagueEntrantUpsert> $entrants
     */
    public function __construct(
        public string $leagueId,
        public array $entrants,
        public LeagueEntrantSource $source = LeagueEntrantSource::Import,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
