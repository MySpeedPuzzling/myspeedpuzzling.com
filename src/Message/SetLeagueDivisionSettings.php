<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueDivisionTables;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * "Can players move between divisions during the season?" and which division tables (moving-divisions.md Part 1) - the
 * plain settings `divisionsFrom` / `divisionTables` of the league's rules. Switching to divisions from the event is
 * refused while somebody is linked to teams of two divisions (LeagueLinkRefused::TEAMS_IN_SEVERAL_DIVISIONS) and maps
 * the events' divisions by name (LeagueEventDivisionMapping); switching back is always allowed.
 */
readonly final class SetLeagueDivisionSettings implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public LeagueDivisionsFrom $divisionsFrom,
        public LeagueDivisionTables $divisionTables = LeagueDivisionTables::PlayedHere,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
