<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

/**
 * The pairs and teams a player belongs to, as the pair/team estimates offer them (ViewerLineUps,
 * docs/features/pair-team-predictions/README.md D2, D3, D7) - ONE statement for the puzzle page:
 * - the teams in the co-puzzler picker's order: GetCoPuzzlers::forPlayer()'s SQL rule (last RECENT_DAYS days latest
 *   first, then how often, then the recency-weighted score) - pinned equal to it by GetViewerLineUpsTest;
 * - without a team that has a member blocked EITHER way (D7: blocked either way, never - stricter than the picker,
 *   which hides only the viewer's own blocks); archived teams come with their flag;
 * - without a team that has no result yet and a member private to the viewer (D7): a time for it would tell a stranger
 *   roughly how fast that person is;
 * - private members masked by PrivateProfileAccess (code only);
 * - on every row the viewer's results of the last RECENT_DAYS days by kind (D3's habit) and whether they are in a pair /
 *   in a team at all, the ones left out here counted too - evaluated once;
 * - `results_together` = the printed "N together" (ResultsTogether: completed, not waiting for verification), while
 *   `times_count` (every result) keeps the picker's order and who is offered.
 *
 * GetCoPuzzlers itself is the add form's and is left as it is; this statement skips its favourites lookup (a
 * second statement), which the line-ups do not need.
 */
readonly final class GetViewerLineUps
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * @return list<array{
     *     team_id: string,
     *     team_name: null|string,
     *     team_size: int,
     *     times_count: int,
     *     results_together: int,
     *     last_together_at: null|string,
     *     archived: bool,
     *     player_id: null|string,
     *     guest_name: null|string,
     *     player_code: null|string,
     *     player_name: null|string,
     *     player_avatar: null|string,
     *     player_country: null|string,
     *     player_hidden: bool,
     *     habit: null|string,
     * }>
     */
    public function forPlayer(string $playerId): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('hidden_member.player_id');
        $noHiddenMember = $notHidden === ''
            ? ''
            : " AND NOT EXISTS (SELECT 1 FROM puzzling_team_member hidden_member WHERE hidden_member.team_id = team.id AND NOT (TRUE{$notHidden}))";
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('player');
        $unseenIsPrivate = $this->privateProfileAccess->sqlIsPrivate('unseen_player');
        $resultsTogether = ResultsTogether::condition('together');
        $halfLife = 60;
        $now = $this->clock->now();
        $recentSince = $now->modify('-' . GetCoPuzzlers::RECENT_DAYS . ' days')->format('Y-m-d H:i:s');

        $query = <<<SQL
-- Both MATERIALIZED, each worked out once: left to choose, PostgreSQL took the few rows it expected of `teams` as a reason to walk over
-- every team there is and to count the habit anew for each of them - 20 s for somebody with many pairs and teams
WITH teams AS MATERIALIZED (
    SELECT
        team.id AS team_id,
        team.name AS team_name,
        team.size AS team_size,
        me.id AS my_member_id,
        stats.times_count,
        stats.results_together,
        stats.last_together_at,
        stats.score,
        (archive.id IS NOT NULL) AS archived
    FROM puzzling_team_member me
    INNER JOIN puzzling_team team ON team.id = me.team_id
    INNER JOIN LATERAL (
        SELECT
            COUNT(*) AS times_count,
            COUNT(*) FILTER (WHERE {$resultsTogether}) AS results_together,
            MAX(COALESCE(finished_at, tracked_at)) AS last_together_at,
            COALESCE(SUM(1.0 / (1 + GREATEST(0, EXTRACT(EPOCH FROM (CAST(:now AS TIMESTAMP) - COALESCE(finished_at, tracked_at))) / 86400.0) / {$halfLife})), 0) AS score
        FROM puzzle_solving_time together
        WHERE puzzling_team_id = team.id
    ) stats ON TRUE
    LEFT JOIN puzzling_team_archive archive ON archive.team_id = team.id AND archive.player_id = me.player_id
    WHERE me.player_id = :playerId
        AND (stats.times_count > 0 OR team.name IS NOT NULL OR team.prepared_by_id IS NOT NULL)
        {$noHiddenMember}
        AND NOT EXISTS (
            SELECT 1
            FROM puzzling_team_member other
            INNER JOIN user_block block ON (block.blocker_id = :playerId AND block.blocked_id = other.player_id)
                OR (block.blocked_id = :playerId AND block.blocker_id = other.player_id)
            WHERE other.team_id = team.id
        )
        -- Nothing solved together yet: only with people the viewer may see (D7), as in "Choose people…"
        AND (stats.times_count > 0 OR NOT EXISTS (
            SELECT 1
            FROM puzzling_team_member unseen
            INNER JOIN player unseen_player ON unseen_player.id = unseen.player_id
            WHERE unseen.team_id = team.id AND unseen.id <> me.id AND {$unseenIsPrivate}
        ))
),
habit AS MATERIALIZED (
    SELECT json_build_object(
        'solo', COUNT(*) FILTER (WHERE recent.size IS NULL),
        'pair', COUNT(*) FILTER (WHERE recent.size = 2),
        'team', COUNT(*) FILTER (WHERE recent.size >= 3),
        'in_pair', EXISTS (SELECT 1 FROM puzzling_team_member mine INNER JOIN puzzling_team own ON own.id = mine.team_id WHERE mine.player_id = :playerId AND own.size = 2),
        'in_team', EXISTS (SELECT 1 FROM puzzling_team_member mine INNER JOIN puzzling_team own ON own.id = mine.team_id WHERE mine.player_id = :playerId AND own.size >= 3)
    ) AS counts
    FROM (
        SELECT NULL::int AS size
        FROM puzzle_solving_time own
        WHERE own.player_id = :playerId
            AND own.puzzling_team_id IS NULL
            AND COALESCE(own.finished_at, own.tracked_at) >= CAST(:recentSince AS TIMESTAMP)
        UNION ALL
        SELECT group_team.size
        FROM puzzling_team_member mine
        INNER JOIN puzzling_team group_team ON group_team.id = mine.team_id
        INNER JOIN puzzle_solving_time together ON together.puzzling_team_id = mine.team_id
        WHERE mine.player_id = :playerId
            AND COALESCE(together.finished_at, together.tracked_at) >= CAST(:recentSince AS TIMESTAMP)
    ) recent
)
SELECT
    teams.team_id,
    teams.team_name,
    teams.team_size,
    teams.times_count,
    teams.results_together,
    teams.last_together_at,
    teams.archived,
    member.player_id,
    member.guest_name,
    player.code AS player_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE player.name END AS player_name,
    CASE WHEN {$isPrivate} THEN NULL ELSE player.avatar END AS player_avatar,
    CASE WHEN {$isPrivate} THEN NULL ELSE player.country END AS player_country,
    (member.player_id IS NOT NULL AND {$isPrivate}) AS player_hidden,
    CAST(habit.counts AS text) AS habit
FROM teams
CROSS JOIN habit
INNER JOIN puzzling_team_member member ON member.team_id = teams.team_id AND member.id <> teams.my_member_id
LEFT JOIN player ON player.id = member.player_id
ORDER BY
    CASE WHEN teams.last_together_at >= CAST(:recentSince AS TIMESTAMP) THEN teams.last_together_at END DESC NULLS LAST,
    teams.times_count DESC,
    teams.score DESC,
    teams.team_id,
    member.position
SQL;

        /**
         * @var list<array{
         *     team_id: string,
         *     team_name: null|string,
         *     team_size: int,
         *     times_count: int,
         *     results_together: int,
         *     last_together_at: null|string,
         *     archived: bool,
         *     player_id: null|string,
         *     guest_name: null|string,
         *     player_code: null|string,
         *     player_name: null|string,
         *     player_avatar: null|string,
     *     player_country: null|string,
         *     player_hidden: bool,
         *     habit: null|string,
         * }> $rows
         */
        $rows = $this->database->fetchAllAssociative($query, [
            'playerId' => $playerId,
            'now' => $now->format('Y-m-d H:i:s'),
            'recentSince' => $recentSince,
        ]);

        return $rows;
    }

    /**
     * The printed "N together" of one pair/team (ResultsTogether) - the frozen pair/team prediction stores it on add
     * (GroupShownPredictor), so a recap says what the puzzle page said. One statement.
     */
    public function resultsTogetherOf(string $teamId): int
    {
        if (Uuid::isValid($teamId) === false) {
            return 0;
        }

        $resultsTogether = ResultsTogether::condition('together');

        /** @var int|string|false $count */
        $count = $this->database->fetchOne(
            "SELECT COUNT(*) FROM puzzle_solving_time together WHERE together.puzzling_team_id = :teamId AND {$resultsTogether}",
            ['teamId' => $teamId],
        );

        return (int) $count;
    }

    /**
     * Of these players (the viewer's visible co-puzzlers), the ones "Choose people…" may offer (D7): registered with a
     * solo pace at any piece count (a pair number needs one), not blocked either way. One statement, the chooser only.
     *
     * @param list<string> $playerIds
     *
     * @return list<string> the ids that may be chosen
     */
    public function choosable(string $viewerId, array $playerIds): array
    {
        $playerIds = array_values(array_filter($playerIds, static fn (string $id): bool => Uuid::isValid($id)));

        if ($playerIds === [] || Uuid::isValid($viewerId) === false) {
            return [];
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('candidate.id');

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(<<<SQL
SELECT candidate.id
FROM player candidate
WHERE candidate.id IN (SELECT unnest(CAST(:ids AS uuid[])))
    AND candidate.id <> :viewerId
    AND EXISTS (SELECT 1 FROM player_baseline pace WHERE pace.player_id = candidate.id AND pace.baseline_seconds > 0)
    AND NOT EXISTS (
        SELECT 1 FROM user_block block
        WHERE (block.blocker_id = :viewerId AND block.blocked_id = candidate.id)
            OR (block.blocker_id = candidate.id AND block.blocked_id = :viewerId)
    ){$notHidden}
SQL, [
            'ids' => '{' . implode(',', $playerIds) . '}',
            'viewerId' => $viewerId,
        ]);

        return $ids;
    }
}
