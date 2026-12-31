<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

/**
 * How many results the round pages list for this viewer, as SQL for a statement that reads many rounds at once ("48
 * results" on a past event's line, docs/features/events-page/README.md "Past events"). The same rows GetRoundResults and
 * the published official results (OfficialEntrantsView) give, so a line never promises more than the page shows:
 *
 * - one result per person or group and puzzle, a relay team once, no suspicious time, no time-less one;
 * - not a private person's, nor a group's with only private members (PrivateProfileAccess);
 * - not a blocked player's, nor a group's or an official entry's with one (HiddenPlayers).
 *
 * A round with both lists counts the larger one, never their sum (OccurrenceRounds): people put their official result on
 * their profile too, and "48 results" is read as how many took part.
 *
 * The viewer's own rows that only they see (their time while their profile is private, an official pair with somebody they
 * blocked) are not counted. A result waiting for its moment (docs/features/hidden-results.md) is no result yet.
 * ShownRoundResultsTest compares the number with the pages.
 */
readonly final class ShownRoundResults
{
    public function __construct(
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * SELECT `round_id`, `results_count` of the times puzzlers added and the imported ones, one row per round that has
     * any. For every round one pass over the linked times: counted round by round it costs ten times as much. For the
     * rounds of one series or organization only their own times are read, so that its page does not grow with the site;
     * `OFFSET 0` keeps the planner from pulling the conditions into the read of each round.
     *
     * @param string $roundIds a SELECT of the rounds' ids; empty = every round
     */
    public function sqlAddedPerRound(string $roundIds = ''): string
    {
        $times = 'puzzle_solving_time';

        if ($roundIds !== '') {
            $times = <<<SQL
(
        SELECT time_of_round.*
        FROM ({$roundIds}) of_round
        CROSS JOIN LATERAL (
            SELECT * FROM puzzle_solving_time linked_time WHERE linked_time.competition_round_id = of_round.id OFFSET 0
        ) time_of_round
        OFFSET 0
    )
SQL;
        }

        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('private_player');
        $memberIsPrivate = $this->privateProfileAccess->sqlIsPrivate('other_player');
        // The tracker of a pair's or team's time is one of its members - sqlExcludeTeam() decides about those
        $notBlocked = $this->hiddenPlayers->sqlExclude('(CASE WHEN pst.team IS NULL THEN pst.player_id END)');
        $noBlockedMember = $this->hiddenPlayers->sqlExcludeTeam('pst.team');

        return <<<SQL
SELECT listed.round_id, COUNT(*) AS results_count
FROM (
    SELECT pst.competition_round_id AS round_id
    FROM {$times} pst
    WHERE pst.competition_round_id IS NOT NULL
        AND pst.suspicious = false
        AND (pst.seconds_to_solve IS NOT NULL OR pst.pieces_placed IS NOT NULL OR pst.relay_result_id IS NOT NULL)
        AND (pst.puzzling_team_id IS NOT NULL OR pst.player_id IS NULL OR pst.player_id NOT IN (
            SELECT private_player.id FROM player private_player WHERE {$isPrivate}
        ))
        AND (pst.puzzling_team_id IS NULL OR pst.puzzling_team_id NOT IN (
            SELECT private_member.team_id
            FROM puzzling_team_member private_member
            INNER JOIN player private_player ON private_player.id = private_member.player_id AND {$isPrivate}
            WHERE NOT EXISTS (
                SELECT 1
                FROM puzzling_team_member other_member
                LEFT JOIN player other_player ON other_player.id = other_member.player_id
                WHERE other_member.team_id = private_member.team_id AND ({$memberIsPrivate}) IS NOT TRUE
            )
        ))
        {$notBlocked}
        {$noBlockedMember}
    GROUP BY
        pst.competition_round_id,
        CASE WHEN pst.relay_result_id IS NULL THEN pst.puzzle_id END,
        COALESCE(pst.relay_result_id, pst.puzzling_team_id, pst.player_id, pst.id)
) listed
GROUP BY listed.round_id
SQL;
    }

    /**
     * SELECT `round_id`, `ranked_count`, `shown_count` of the published rounds: the ranked official results and those
     * this viewer is shown. Joined, not asked round by round: that was most of the estimated cost of the events page's
     * statement, and Postgres compiled it (JIT) on every page view - 55 ms for 13 ms of work.
     *
     * @param string $roundIds a SELECT of the rounds' ids; empty = every round
     */
    public function sqlOfficialPerRound(string $roundIds = ''): string
    {
        $ofRounds = $roundIds !== '' ? "AND official_round.id IN ({$roundIds})" : '';
        $ranked = GetPublishedRoundResults::sqlRankedEntriesCount('official_round');
        $notBlocked = $this->hiddenPlayers->sqlExclude('official_participant.player_id');
        $shown = 'official.ranked_count';

        if ($notBlocked !== '') {
            $memberNotBlocked = $this->hiddenPlayers->sqlExclude('blocked_member.player_id');
            $shown = GetPublishedRoundResults::sqlRankedEntriesCount('official', $notBlocked, <<<SQL
 AND NOT EXISTS (
                SELECT 1
                FROM competition_participant_round blocked_entry
                INNER JOIN competition_participant blocked_member ON blocked_member.id = blocked_entry.participant_id AND blocked_member.deleted_at IS NULL
                WHERE blocked_entry.team_id = official_team.id AND NOT (TRUE{$memberNotBlocked})
            )
SQL);
        }

        return <<<SQL
SELECT official.id AS round_id, official.ranked_count, {$shown} AS shown_count
FROM (
    SELECT official_round.id, official_round.category, ({$ranked}) AS ranked_count
    FROM competition_round official_round
    WHERE official_round.results_published_at IS NOT NULL
        {$ofRounds}
) official
SQL;
    }
}
