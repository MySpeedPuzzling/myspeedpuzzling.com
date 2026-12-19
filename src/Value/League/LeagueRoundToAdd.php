<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * One round of AddRoundsToLeague: into the week `weekId`, or (null) into the week its date falls in - a new week when
 * none does. `newWeek` = "A new week of its own" (moving-divisions.md Part 5): a week starting on the night's day, one
 * for all divisions of the night, never a make-up - refused together with `weekId`.
 */
final readonly class LeagueRoundToAdd
{
    public function __construct(
        public LeagueWeekRoundSetting $round,
        public null|string $weekId = null,
        public bool $newWeek = false,
    ) {
    }
}
