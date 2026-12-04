<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * One round of AddRoundsToLeague: into the week `weekId`, or (null) into the week its date falls in - a new week when
 * none does.
 */
final readonly class LeagueRoundToAdd
{
    public function __construct(
        public LeagueWeekRoundSetting $round,
        public null|string $weekId = null,
    ) {
    }
}
