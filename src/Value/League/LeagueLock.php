<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * The one lock key (SerializedByLock) of every write to a league - its settings, divisions, sides, weeks, teams and
 * links take turns per league (docs/features/leagues/README.md "Write model").
 *
 * Lock order, one everywhere: league → events. Only ImportLeagueRoster takes both - the league's key first (its
 * lockKey()), then every venue's CompetitionParticipantsLock, sorted (LockUntilCommittedMiddleware). No handler holding
 * an event's participants lock dispatches a league message (SerializedByLockMessagesTest): a step that writes an event
 * and a league dispatches the league message on its own, after the event's.
 */
final readonly class LeagueLock
{
    public static function key(string $leagueId): string
    {
        return 'league:' . strtolower($leagueId);
    }
}
