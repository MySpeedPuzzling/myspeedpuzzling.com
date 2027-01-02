<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerBaselineCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\StatisticalInputsSql;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;

/**
 * The inputs of the pair/team model's forward path - "these line-ups × these puzzles, now"
 * (docs/features/puzzle-intelligence/README.md "Pair and team predictions: the forward path") - in ONE statement,
 * however many line-ups and puzzles. Only inputs: the prediction is GroupPredictionModel::predictRow(), the replay's own
 * calculator (Services\Insights\GroupLineUpEstimateSource).
 *
 * Read live (as of now): every member's latest pace-history row per piece count (drift included) and the scaling
 * exponent - the same rows the replay's PaceTimeline would use; the puzzle's shown difficulty (puzzle_difficulty) and
 * picture estimate (none for a secret puzzle), whether it is secret; which registered members have any time of the
 * puzzle (solo, or in any pair/team - the first try / repeat decision and H2's knowers, GetGroupPredictionResults'
 * rule); the line-up's latest earlier time on the puzzle that the model could predict (boxed, with seconds, not
 * suspicious, some member with a pace before it - GroupResultSet::isPredictable()), i.e. the own earlier time.
 * Stored by the daily job (as of the fit): the fit (group_prediction_fit of the version), the pair's/team's synergy sums
 * and its members' offset sums, the puzzle's H3 sums (GroupForwardStateWriter).
 *
 * Fails closed: no fit of the version, or no pace history yet → no rows. Rows only for line-ups the viewer belongs to
 * and with nobody blocked either way between the viewer and a member - the caller passes only allowed line-ups
 * (ViewerLineUps), this is the second lock. Nothing of a member is returned on its own: paces and offset sums go into
 * one aggregate number per puzzle in the source.
 *
 * The rows: one per line-up × puzzle; the fit, the scaling exponent and the members' paces and sums (no reference to a
 * puzzle) only on the first row.
 */
readonly final class GetLineUpEstimateInputs
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @param list<LineUp> $lineUps
     * @param list<string> $puzzleIds unique
     * @return list<array{position: int|string, puzzle_id: string, pieces_count: int|string, secret: bool|int|string, sample_size: null|int|string, sum_log_indices: null|float|string, difficulty_score: null|float|string, image_log: null|float|string, team_results: null|int|string, team_weight_sum: null|float|string, team_residual_sum: null|float|string, team_last_ts: null|float|int|string, puzzle_weight_sum: null|float|string, puzzle_residual_sum: null|float|string, puzzle_last_ts: null|float|int|string, own_seconds: null|int|string, knowers: int|string, fit_parameters: null|string, scaling_exponent: null|float|string, members: null|string}>
     */
    public function rows(string $viewerId, array $lineUps, array $puzzleIds, DateTimeImmutable $now, int $modelVersion, null|string $excludeTimeId = null): array
    {
        if ($lineUps === [] || $puzzleIds === []) {
            return [];
        }

        /** @var list<array{position: int|string, puzzle_id: string, pieces_count: int|string, secret: bool|int|string, sample_size: null|int|string, sum_log_indices: null|float|string, difficulty_score: null|float|string, image_log: null|float|string, team_results: null|int|string, team_weight_sum: null|float|string, team_residual_sum: null|float|string, team_last_ts: null|float|int|string, puzzle_weight_sum: null|float|string, puzzle_residual_sum: null|float|string, puzzle_last_ts: null|float|int|string, own_seconds: null|int|string, knowers: int|string, fit_parameters: null|string, scaling_exponent: null|float|string, members: null|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(self::statement($excludeTimeId !== null), [
            ...self::parameters($viewerId, $lineUps, $puzzleIds, $now, $modelVersion),
            ...($excludeTimeId !== null ? ['excludeTimeId' => $excludeTimeId] : []),
        ]);

        return $rows;
    }

    /**
     * statement()'s parameters
     *
     * @param list<LineUp> $lineUps
     * @param list<string> $puzzleIds
     * @return array{viewerId: string, lineUps: string, puzzleIds: string, now: string, version: int}
     */
    public static function parameters(string $viewerId, array $lineUps, array $puzzleIds, DateTimeImmutable $now, int $modelVersion): array
    {
        $encoded = [];

        foreach ($lineUps as $position => $lineUp) {
            $encoded[] = ['position' => $position, 'team_id' => $lineUp->teamId, 'players' => $lineUp->playerIds, 'guests' => $lineUp->guestCount];
        }

        return [
            'viewerId' => $viewerId,
            'lineUps' => json_encode($encoded, JSON_THROW_ON_ERROR),
            'puzzleIds' => '{' . implode(',', $puzzleIds) . '}',
            'now' => $now->format('Y-m-d H:i:s'),
            'version' => $modelVersion,
        ];
    }

    /**
     * The statement (:viewerId, :lineUps as JSON [{position, team_id, players, guests}], :puzzleIds as a uuid[] literal,
     * :now, :version; with $leavesOneOut also :excludeTimeId, a result that is being edited: neither somebody's earlier time
     * of the puzzle nor the line-up's own) - public for EXPLAIN on a copy (docs/features/puzzle-intelligence/README.md "the forward path").
     */
    public static function statement(bool $leavesOneOut = false): string
    {
        $notTheOne = $leavesOneOut ? 'AND pst.id <> CAST(:excludeTimeId AS uuid)' : '';
        $notSecret = StatisticalInputsSql::NOT_SECRET;
        $fingerprint = PuzzleImageFingerprint::sql('p.image');
        $fitAndBuild = self::fitAndBuildSql();
        $members = self::membersSql();

        return "
            WITH {$fitAndBuild}
            line_ups AS MATERIALIZED (
                SELECT l.position, CAST(l.team_id AS uuid) AS team_id, l.players, l.guests
                FROM json_to_recordset(CAST(:lineUps AS json)) AS l(position int, team_id text, players uuid[], guests int)
                WHERE CAST(:viewerId AS uuid) = ANY (l.players)
                    -- Nobody blocked either way between the viewer and a member (ViewerLineUps leaves such line-ups out already)
                    AND NOT EXISTS (
                        SELECT 1
                        FROM user_block b
                        WHERE (b.blocker_id = CAST(:viewerId AS uuid) AND b.blocked_id = ANY (l.players))
                            OR (b.blocked_id = CAST(:viewerId AS uuid) AND b.blocker_id = ANY (l.players))
                    )
            ),
            line_up_players AS MATERIALIZED (
                SELECT DISTINCT unnest(l.players) AS player_id FROM line_ups l
            ),
            listed AS MATERIALIZED (
                SELECT
                    p.id AS puzzle_id,
                    p.pieces_count,
                    NOT ({$notSecret}) AS secret,
                    pd.sample_size,
                    pd.sum_log_indices,
                    pd.difficulty_score,
                    img.log_difficulty AS image_log
                FROM puzzle p
                LEFT JOIN puzzle_difficulty pd ON pd.puzzle_id = p.id
                LEFT JOIN puzzle_difficulty_estimate img ON img.puzzle_id = p.id AND img.image_fingerprint = {$fingerprint} AND {$notSecret}
                WHERE p.id = ANY (CAST(:puzzleIds AS uuid[]))
            ),
            -- Who of the members has any time of the puzzle, any way (with or without seconds, suspicious or not: they have
            -- seen it) - GetGroupPredictionResults' member_first rule
            known_puzzles AS MATERIALIZED (
                SELECT pst.player_id, pst.puzzle_id
                FROM puzzle_solving_time pst
                WHERE pst.puzzling_type = 'solo'
                    {$notTheOne}
                    AND pst.player_id IN (SELECT lp.player_id FROM line_up_players lp)
                    AND pst.puzzle_id IN (SELECT li.puzzle_id FROM listed li)
                UNION
                SELECT m.player_id, pst.puzzle_id
                FROM puzzle_solving_time pst
                JOIN puzzling_team_member m ON m.team_id = pst.puzzling_team_id
                WHERE pst.puzzling_type IN ('duo', 'team')
                    {$notTheOne}
                    AND pst.puzzle_id IN (SELECT li.puzzle_id FROM listed li)
                    AND m.player_id IN (SELECT lp.player_id FROM line_up_players lp)
            ),
            -- The line-up's latest earlier time on the puzzle the model could predict (GroupResultSet::isPredictable():
            -- boxed, with seconds, not suspicious, some member with a pace before it; secret puzzles get nothing anyway)
            own AS MATERIALIZED (
                SELECT DISTINCT ON (pst.puzzling_team_id, pst.puzzle_id) pst.puzzling_team_id AS team_id, pst.puzzle_id, pst.seconds_to_solve
                FROM puzzle_solving_time pst
                WHERE pst.puzzling_team_id IN (SELECT l.team_id FROM line_ups l WHERE l.team_id IS NOT NULL)
                    AND pst.puzzle_id IN (SELECT li.puzzle_id FROM listed li)
                    AND pst.puzzling_type IN ('duo', 'team')
                    AND pst.suspicious = false
                    AND pst.seconds_to_solve > 0
                    AND pst.unboxed = false
                    {$notTheOne}
                    AND EXISTS (
                        SELECT 1
                        FROM puzzling_team_member om
                        JOIN player_pace_history h ON h.player_id = om.player_id
                        WHERE om.team_id = pst.puzzling_team_id
                            AND h.baseline_seconds > 0
                            AND (h.valid_from, h.valid_from_tracked_at) < (COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at)
                    )
                ORDER BY pst.puzzling_team_id, pst.puzzle_id, COALESCE(pst.finished_at, pst.tracked_at) DESC, pst.tracked_at DESC, pst.id DESC
            ),
            {$members}
            SELECT
                l.position,
                li.puzzle_id,
                li.pieces_count,
                li.secret,
                li.sample_size,
                li.sum_log_indices,
                li.difficulty_score,
                li.image_log,
                ts.results AS team_results,
                ts.weight_sum AS team_weight_sum,
                ts.residual_sum AS team_residual_sum,
                EXTRACT(EPOCH FROM ts.last_solved_at) AS team_last_ts,
                ps.weight_sum AS puzzle_weight_sum,
                ps.residual_sum AS puzzle_residual_sum,
                EXTRACT(EPOCH FROM ps.last_solved_at) AS puzzle_last_ts,
                own.seconds_to_solve AS own_seconds,
                (SELECT count(*) FROM known_puzzles k WHERE k.puzzle_id = li.puzzle_id AND k.player_id = ANY (l.players)) AS knowers,
                CASE WHEN row_number() OVER (ORDER BY l.position, li.puzzle_id) = 1 THEN fit.parameters END AS fit_parameters,
                CASE WHEN row_number() OVER (ORDER BY l.position, li.puzzle_id) = 1 THEN build.scaling_exponent END AS scaling_exponent,
                CASE WHEN row_number() OVER (ORDER BY l.position, li.puzzle_id) = 1 THEN CAST(members.members AS text) END AS members
            FROM line_ups l
            CROSS JOIN listed li
            CROSS JOIN fit
            CROSS JOIN build
            CROSS JOIN members
            LEFT JOIN group_prediction_team_state ts ON ts.model_version = :version AND ts.team_id = l.team_id
            LEFT JOIN group_prediction_puzzle_state ps ON ps.model_version = :version AND ps.puzzle_id = li.puzzle_id
            LEFT JOIN own ON own.team_id = l.team_id AND own.puzzle_id = li.puzzle_id
            ORDER BY l.position, li.puzzle_id
        ";
    }

    /**
     * The CTEs `fit` (the stored fit of :version - none while its state is missing: fail closed) and `build` (the pace
     * history's scaling exponent), each one row or none - shared with GetLineUpSynergyInputs (Insights "How you do
     * together"), so both read the same fit the same way. Ends with a comma.
     */
    public static function fitAndBuildSql(): string
    {
        $defaultExponent = PlayerBaselineCalculator::SCALING_EXPONENT_DEFAULT;

        return "
            fit AS MATERIALIZED (
                SELECT CAST(f.parameters AS text) AS parameters
                FROM group_prediction_fit f
                WHERE f.model_version = :version
                    -- A fit without its state (written by an older job, before the deploy's first run) answers nothing:
                    -- every line-up would read as strangers (no synergy, no member sums) - fail closed instead
                    AND EXISTS (SELECT 1 FROM group_prediction_member_state s WHERE s.model_version = f.model_version)
            ),
            build AS MATERIALIZED (
                SELECT COALESCE(b.scaling_exponent, {$defaultExponent}) AS scaling_exponent
                FROM pace_history_build b
                WHERE b.id = 1
            ),
        ";
    }

    /**
     * The CTEs `paces` and `members` over a CTE `line_up_players` (player_id) the statement defines first: every
     * player's latest pace-history row per piece count before :now and their offset sums of :version, as ONE json
     * value (GroupForwardInputs::membersOf() reads it) - shared with GetLineUpSynergyInputs. The last CTE: no comma after it.
     */
    public static function membersSql(): string
    {
        return "
            -- Every member's latest pace-history row per piece count before now (PaceTimeline merges rows of one moment
            -- keeping the later one - qualifying_count)
            paces AS MATERIALIZED (
                SELECT latest.player_id, json_agg(json_build_array(
                    latest.pieces_count,
                    latest.baseline_seconds,
                    latest.drift,
                    EXTRACT(EPOCH FROM latest.valid_from),
                    EXTRACT(EPOCH FROM latest.valid_from_tracked_at)
                ) ORDER BY latest.pieces_count) AS pace_rows
                FROM (
                    SELECT DISTINCT ON (h.player_id, h.pieces_count) h.player_id, h.pieces_count, h.baseline_seconds, h.drift, h.valid_from, h.valid_from_tracked_at
                    FROM player_pace_history h
                    WHERE h.player_id IN (SELECT lp.player_id FROM line_up_players lp)
                        AND (h.valid_from, h.valid_from_tracked_at) < (CAST(:now AS timestamp), CAST(:now AS timestamp))
                    ORDER BY h.player_id, h.pieces_count, h.valid_from DESC, h.valid_from_tracked_at DESC, h.qualifying_count DESC
                ) latest
                GROUP BY latest.player_id
            ),
            members AS MATERIALIZED (
                SELECT json_agg(json_build_array(
                    lp.player_id,
                    pc.pace_rows,
                    ms.results,
                    ms.residual_sum,
                    ms.known_results,
                    ms.known_residual_sum
                )) AS members
                FROM line_up_players lp
                LEFT JOIN paces pc ON pc.player_id = lp.player_id
                LEFT JOIN group_prediction_member_state ms ON ms.model_version = :version AND ms.player_id = lp.player_id
            )
        ";
    }
}
