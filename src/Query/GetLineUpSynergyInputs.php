<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

/**
 * Insights "How you do together" (docs/features/pair-team-predictions/README.md "As built (step 6)") - the inputs of
 * every pair/team of the viewer in ONE statement, however many: the stored pair/team model state (the fit, the
 * pair's/team's synergy sums, its members' offset sums - GroupForwardStateWriter) and every member's latest pace rows,
 * read by the forward path's own fragments (GetLineUpEstimateInputs::fitAndBuildSql() / membersSql()). Only inputs:
 * LineUpSynergies turns them into the rule part and the synergy with GroupPredictionModel::predictRow().
 *
 * Which pairs/teams: the viewer's own (puzzling_team_member), with at least one result together that is not waiting
 * for verification; none with a member blocked EITHER way (D7 - stricter than HiddenPlayers, which hides only the
 * viewer's own blocks). Every member as the viewer may see them: a private player who has not let the viewer see them
 * comes with the private flag (PrivateProfileAccess), the reader drops their id and name.
 *
 * Fails closed: no fit of the version (or no stored state yet) → no rows at all, never another version.
 */
readonly final class GetLineUpSynergyInputs
{
    public function __construct(
        private Connection $connection,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * One row per pair/team (only $teamId when given - a pair's/team's own page); the fit, the scaling exponent and the members' paces and sums only on the first row.
     *
     * @return list<array{team_id: string, team_name: null|string, results_count: int|string, pieces_count: int|string, last_together_at: null|string, archived: bool, people: string, team_results: null|int|string, team_weight_sum: null|float|string, team_residual_sum: null|float|string, team_last_ts: null|float|int|string, fit_parameters: null|string, scaling_exponent: null|float|string, members: null|string}>
     */
    public function rows(string $viewerId, DateTimeImmutable $now, int $modelVersion, null|string $teamId = null): array
    {
        if (Uuid::isValid($viewerId) === false || ($teamId !== null && Uuid::isValid($teamId) === false)) {
            return [];
        }

        $fitAndBuild = GetLineUpEstimateInputs::fitAndBuildSql();
        $members = GetLineUpEstimateInputs::membersSql();
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('pl');
        $onlyTeam = $teamId !== null ? 'AND me.team_id = CAST(:teamId AS uuid)' : '';

        /** @var list<array{team_id: string, team_name: null|string, results_count: int|string, pieces_count: int|string, last_together_at: null|string, archived: bool, people: string, team_results: null|int|string, team_weight_sum: null|float|string, team_residual_sum: null|float|string, team_last_ts: null|float|int|string, fit_parameters: null|string, scaling_exponent: null|float|string, members: null|string}> $rows */
        $rows = $this->connection->fetchAllAssociative("
            WITH {$fitAndBuild}
            teams AS MATERIALIZED (
                SELECT t.id AS team_id, t.name AS team_name, stats.results_count, stats.pieces_count, stats.last_together_at, (archive.id IS NOT NULL) AS archived
                FROM puzzling_team_member me
                JOIN puzzling_team t ON t.id = me.team_id
                JOIN LATERAL (
                    -- Their printed N together (ResultsTogether: completed, not waiting for verification - the
                    -- estimate card's and the add form's number), and the piece count they solve most (the larger one
                    -- on a tie)
                    SELECT COUNT(*) AS results_count, mode() WITHIN GROUP (ORDER BY p.pieces_count DESC) AS pieces_count,
                        MAX(COALESCE(pst.finished_at, pst.tracked_at)) AS last_together_at
                    FROM puzzle_solving_time pst
                    JOIN puzzle p ON p.id = pst.puzzle_id
                    WHERE pst.puzzling_team_id = t.id
                        AND " . ResultsTogether::condition('pst') . "
                ) stats ON stats.results_count > 0
                LEFT JOIN puzzling_team_archive archive ON archive.team_id = t.id AND archive.player_id = me.player_id
                WHERE me.player_id = CAST(:viewerId AS uuid)
                    {$onlyTeam}
                    AND NOT EXISTS (
                        SELECT 1
                        FROM puzzling_team_member other
                        JOIN user_block b ON (b.blocker_id = CAST(:viewerId AS uuid) AND b.blocked_id = other.player_id)
                            OR (b.blocked_id = CAST(:viewerId AS uuid) AND b.blocker_id = other.player_id)
                        WHERE other.team_id = t.id
                    )
            ),
            line_up_players AS MATERIALIZED (
                SELECT DISTINCT m.player_id
                FROM puzzling_team_member m
                WHERE m.team_id IN (SELECT tm.team_id FROM teams tm)
                    AND m.player_id IS NOT NULL
            ),
            {$members}
            SELECT
                CAST(teams.team_id AS text) AS team_id,
                teams.team_name,
                teams.results_count,
                teams.pieces_count,
                teams.last_together_at,
                teams.archived,
                (
                    SELECT CAST(json_agg(json_build_array(m.player_id, m.guest_name, pl.name, pl.code, {$isPrivate}) ORDER BY m.position, m.member_key) AS text)
                    FROM puzzling_team_member m
                    LEFT JOIN player pl ON pl.id = m.player_id
                    WHERE m.team_id = teams.team_id
                ) AS people,
                ts.results AS team_results,
                ts.weight_sum AS team_weight_sum,
                ts.residual_sum AS team_residual_sum,
                EXTRACT(EPOCH FROM ts.last_solved_at) AS team_last_ts,
                CASE WHEN row_number() OVER (ORDER BY teams.team_id) = 1 THEN fit.parameters END AS fit_parameters,
                CASE WHEN row_number() OVER (ORDER BY teams.team_id) = 1 THEN build.scaling_exponent END AS scaling_exponent,
                CASE WHEN row_number() OVER (ORDER BY teams.team_id) = 1 THEN CAST(members.members AS text) END AS members
            FROM teams
            CROSS JOIN fit
            CROSS JOIN build
            CROSS JOIN members
            LEFT JOIN group_prediction_team_state ts ON ts.model_version = :version AND ts.team_id = teams.team_id
            ORDER BY teams.team_id
        ", [
            'viewerId' => strtolower($viewerId),
            'now' => $now->format('Y-m-d H:i:s'),
            'version' => $modelVersion,
            ...($teamId !== null ? ['teamId' => strtolower($teamId)] : []),
        ]);

        return $rows;
    }

    /**
     * The fit, the scaling exponent and the paces of these players - for a line-up that has no team yet ("set up a
     * team", LineUpSynergies::combinedPace()). Who may be asked about is the caller's rule (ViewerLineUps::newLineUp()).
     * Null without a fit of the version.
     *
     * @param list<string> $playerIds
     *
     * @return null|array{fit_parameters: string, scaling_exponent: float|string, members: string}
     */
    public function ofPlayers(array $playerIds, DateTimeImmutable $now, int $modelVersion): null|array
    {
        $fitAndBuild = GetLineUpEstimateInputs::fitAndBuildSql();
        $members = GetLineUpEstimateInputs::membersSql();

        /** @var false|array{fit_parameters: string, scaling_exponent: float|string, members: string} $row */
        $row = $this->connection->fetchAssociative("
            WITH {$fitAndBuild}
            line_up_players AS MATERIALIZED (
                SELECT DISTINCT unnest(CAST(:playerIds AS uuid[])) AS player_id
            ),
            {$members}
            SELECT fit.parameters AS fit_parameters, build.scaling_exponent, CAST(members.members AS text) AS members
            FROM fit
            CROSS JOIN build
            CROSS JOIN members
        ", [
            'playerIds' => '{' . implode(',', $playerIds) . '}',
            'now' => $now->format('Y-m-d H:i:s'),
            'version' => $modelVersion,
        ]);

        return $row === false ? null : $row;
    }
}
