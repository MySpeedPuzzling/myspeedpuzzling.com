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
     * One row per pair/team; the fit, the scaling exponent and the members' paces and sums only on the first row.
     *
     * @return list<array{team_id: string, team_name: null|string, results_count: int|string, pieces_count: int|string, people: string, team_results: null|int|string, team_weight_sum: null|float|string, team_residual_sum: null|float|string, team_last_ts: null|float|int|string, fit_parameters: null|string, scaling_exponent: null|float|string, members: null|string}>
     */
    public function rows(string $viewerId, DateTimeImmutable $now, int $modelVersion): array
    {
        if (Uuid::isValid($viewerId) === false) {
            return [];
        }

        $fitAndBuild = GetLineUpEstimateInputs::fitAndBuildSql();
        $members = GetLineUpEstimateInputs::membersSql();
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('pl');

        /** @var list<array{team_id: string, team_name: null|string, results_count: int|string, pieces_count: int|string, people: string, team_results: null|int|string, team_weight_sum: null|float|string, team_residual_sum: null|float|string, team_last_ts: null|float|int|string, fit_parameters: null|string, scaling_exponent: null|float|string, members: null|string}> $rows */
        $rows = $this->connection->fetchAllAssociative("
            WITH {$fitAndBuild}
            teams AS MATERIALIZED (
                SELECT t.id AS team_id, t.name AS team_name, stats.results_count, stats.pieces_count
                FROM puzzling_team_member me
                JOIN puzzling_team t ON t.id = me.team_id
                JOIN LATERAL (
                    -- Their printed N together (ResultsTogether: completed, not waiting for verification - the
                    -- estimate card's and the add form's number), and the piece count they solve most (the larger one
                    -- on a tie)
                    SELECT COUNT(*) AS results_count, mode() WITHIN GROUP (ORDER BY p.pieces_count DESC) AS pieces_count
                    FROM puzzle_solving_time pst
                    JOIN puzzle p ON p.id = pst.puzzle_id
                    WHERE pst.puzzling_team_id = t.id
                        AND " . ResultsTogether::condition('pst') . "
                ) stats ON stats.results_count > 0
                WHERE me.player_id = CAST(:viewerId AS uuid)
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
        ]);

        return $rows;
    }
}
