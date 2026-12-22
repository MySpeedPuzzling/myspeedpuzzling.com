<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\League\LeagueNamedItem;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * The whole list of a league's divisions in their order (existing ones by id, new ones without). Removing one that still has teams or week rounds, or adding the first one while week rounds have no division, is refused (LeagueDivisionsInUse) unless `confirmClearing` - then the teams lose their division and those week rounds are removed; a person linked to two teams that now share "no division" keeps one link - a regular one before a substitute one, then the earliest division (the handler returns the others' participant ids - one team per person per division).
 */
readonly final class SetLeagueDivisions implements SerializedByLock
{
    /**
     * @param list<LeagueNamedItem> $divisions
     * @param null|string $actingPlayerId null = the internal API; a league's manager is refused a change that takes nights out of the league (LeagueInputRefused::NIGHTS_NOT_YOURS)
     */
    public function __construct(
        public string $leagueId,
        public array $divisions,
        public bool $confirmClearing = false,
        public null|string $actingPlayerId = null,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
