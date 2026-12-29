<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

/**
 * The entrants of a pair/team round with online timing, one row per pair/team (docs/features/online-competitions/
 * join-link.md §3.3) - the SQL the organiser's online pages (control room, review, accuracy report, live.json) read
 * instead of one row per person. A subquery over `:roundId` with:
 * - `participant_id`, `entry_id`: the member who stands for the team in the organiser's actions (confirm, the detail,
 *   the automatic confirmation) - the captain while still one of the team and going, else the first going member by
 *   name; any current member's id names the team to the handlers, whose online entry they read on the captain's row;
 * - `online_row_id`: the row set as the team's captain, **whatever has become of it** (CompetitionTeam::onlineEntryRow(),
 *   the same rule) - the row the team's online entry hangs on, so evidence recorded before the captain was taken out of
 *   the team or waitlisted stays the team's; null before the first phone wrote (or the row was deleted);
 * - `name`: the team's display name (RoundResultEntry::displayName(): its name, else its members' names joined by ", "
 *   in the organiser's order) - organiser names only, never a linked player's profile; `country` null;
 * - `presence_key`: the team's id (the heartbeat's key for every member's phone, OnlineAccessLightContext);
 * - `team_id`, and the team's official result (`result_seconds`, `result_pieces_placed`, `result_did_not_start`, and its
 *   extra time mark `result_in_extra_time` - docs/features/online-competitions/extra-time.md).
 * A team without a going member is left out (nobody of it competes).
 */
final class OnlineTeamEntrants
{
    public static function sql(): string
    {
        $going = CompetitionParticipantGoing::sql('mp');

        return <<<SQL
SELECT
    holder.participant_id,
    holder.row_id AS entry_id,
    ct.online_captain_round_id AS online_row_id,
    COALESCE(ct.name, members.names) AS name,
    NULL::varchar AS country,
    ct.id AS presence_key,
    ct.id AS team_id,
    ct.result_seconds,
    ct.result_pieces_placed,
    ct.result_did_not_start,
    ct.result_in_extra_time,
    ct.result_solved_offline_at,
    ct.result_entered_by_id,
    ct.result_entered_at
FROM competition_team ct
INNER JOIN LATERAL (
    SELECT m.id AS row_id, m.participant_id
    FROM competition_participant_round m
    INNER JOIN competition_participant mp ON mp.id = m.participant_id
    WHERE m.team_id = ct.id
        AND {$going}
    ORDER BY (m.id = ct.online_captain_round_id) DESC, mp.name, mp.id
    LIMIT 1
) holder ON TRUE
CROSS JOIN LATERAL (
    SELECT string_agg(mp.name, ', ' ORDER BY mp.name, mp.id) AS names
    FROM competition_participant_round m
    INNER JOIN competition_participant mp ON mp.id = m.participant_id
    WHERE m.team_id = ct.id
        AND {$going}
) members
WHERE ct.round_id = :roundId
SQL;
    }
}
