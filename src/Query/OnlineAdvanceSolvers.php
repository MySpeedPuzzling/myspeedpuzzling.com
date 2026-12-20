<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

/**
 * Who solves with the runs recorded in advance (docs/features/online-competitions/venue-parts.md §7): the holder of the
 * entry and, of a pair or team, all its members - one row each, with the round and how long the run is on the clock.
 */
final readonly class OnlineAdvanceSolvers
{
    /**
     * @param string $runs a condition on `run` (online_advance_run), or on `person` (competition_participant)
     */
    public static function sql(string $runs): string
    {
        return <<<SQL
SELECT run.id AS run_id, person.id AS participant_id, person.player_id, person.competition_id, held.round_id, run.status, run.code_made_at, run.started_at_ms, run.started_at_ms IS NOT NULL AS started, run.released_at IS NOT NULL AS released,
    CASE WHEN run.status = 'running' THEN run.ends_at_ms END AS filming_until_ms
FROM online_advance_run run
INNER JOIN online_entry ON online_entry.id = run.online_entry_id
INNER JOIN competition_participant_round held ON held.id = online_entry.entry_id
INNER JOIN competition_participant_round member ON member.round_id = held.round_id AND (member.id = held.id OR member.team_id = held.team_id)
INNER JOIN competition_participant person ON person.id = member.participant_id
WHERE {$runs}
SQL;
    }
}
