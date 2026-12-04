<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * The one lock key (SerializedByLock) of every write to a league - its settings, divisions, sides, weeks, teams and
 * links take turns per league. No league write takes CompetitionParticipantsLock: nothing of an event is written
 * (docs/features/leagues/README.md "Write model").
 */
final readonly class LeagueLock
{
    public static function key(string $leagueId): string
    {
        return 'league:' . strtolower($leagueId);
    }
}
