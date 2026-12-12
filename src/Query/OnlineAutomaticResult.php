<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

/**
 * The one "this official result was recorded automatically by online timing" rule (docs/features/online-competitions/
 * join-link.md §3.2): the entry's online entry (`online_entry`, on the person's own row - for a pair/team on its captain's
 * row) was confirmed automatically (`auto_confirmed_at`), and the official result was last written by that confirmation:
 * - written since 2026-12: `result_entered_by_id` is empty (RecordRoundResults::$enteredAutomatically) - every write a
 *   person makes names them, and a reviewer's confirmation clears `auto_confirmed_at`; or
 * - written before (the organiser who turned online timing on, else the event's creator, was credited -
 *   OnlineAutoConfirmation): `result_entered_by_id` is that player and `result_entered_at` lies within a minute after
 *   `auto_confirmed_at` (one `now` read for a whole round's sweep, each write's own clock read after it, whole seconds).
 *   That organiser's own correction inside that minute would read as automatic too - accepted for those older rows.
 * A person's later correction moves `result_entered_at` and is theirs again; a reviewer's confirmation clears
 * `auto_confirmed_at`.
 *
 * Such a result was entered by the puzzler's own tap, not by a person at the desk: readers show "Automatic (online)"
 * and never the organiser the write path credited it to before 2026-12 (`result_entered_by_id` of those older rows is
 * left as it is - docs/TODO.md).
 */
final class OnlineAutomaticResult
{
    /**
     * @param string $onlineEntryRowSql the competition_participant_round id the online entry hangs on (`cpr.id`, a team's
     *                                  `ct.online_captain_round_id`)
     * @param string $entryAlias the entry's alias (`cpr` / `ct`): its `result_entered_at` and `result_entered_by_id`
     */
    public static function sql(string $onlineEntryRowSql, string $entryAlias): string
    {
        return <<<SQL
EXISTS (
    SELECT 1
    FROM online_entry automatic_entry
    INNER JOIN competition_participant_round automatic_row ON automatic_row.id = automatic_entry.entry_id
    INNER JOIN online_round automatic_round ON automatic_round.round_id = automatic_row.round_id
    INNER JOIN competition_round automatic_competition_round ON automatic_competition_round.id = automatic_row.round_id
    INNER JOIN competition automatic_competition ON automatic_competition.id = automatic_competition_round.competition_id
    WHERE automatic_entry.entry_id = {$onlineEntryRowSql}
        AND automatic_entry.auto_confirmed_at IS NOT NULL
        AND {$entryAlias}.result_entered_at IS NOT NULL
        AND (
            {$entryAlias}.result_entered_by_id IS NULL
            OR (
                {$entryAlias}.result_entered_by_id = COALESCE(automatic_round.enabled_by_id, automatic_competition.added_by_player_id)
                AND {$entryAlias}.result_entered_at BETWEEN automatic_entry.auto_confirmed_at - INTERVAL '1 second' AND automatic_entry.auto_confirmed_at + INTERVAL '1 minute'
            )
        )
)
SQL;
    }
}
