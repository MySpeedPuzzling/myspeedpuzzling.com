<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\League\LeagueWeekSetting;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * The whole list of a league's weeks with their rounds (existing weeks by id, new ones without; a week left out is removed with its rounds). `expectedVersion` = LeagueWeeksVersion::of() of the weeks as read - another version meanwhile is refused (LeagueWeeksChanged, 409). A round new to the league must be of its category, of an event of its home and (`actingPlayerId` not null) of an event the player can edit; a round already in the league keeps its place even when it moved out of the home since.
 */
readonly final class SetLeagueWeeks implements SerializedByLock
{
    /**
     * @param list<LeagueWeekSetting> $weeks
     */
    public function __construct(
        public string $leagueId,
        public array $weeks,
        public string $expectedVersion,
        public null|string $actingPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
