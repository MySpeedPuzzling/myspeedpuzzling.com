<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\CursorRows;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\StatisticalInputsSql;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;

/**
 * Every pair/team result the pair/team model replays (docs/features/puzzle-intelligence/README.md "Pair and team
 * predictions"), in the order of the solves - (COALESCE(finished_at, tracked_at), tracked_at, id), the as-of order of
 * the whole insights system: a time with seconds, not suspicious, of a puzzling_team; its members' player ids (null =
 * a guest), whether the puzzle is secret now, and the picture estimate of the puzzle's current picture (none for a
 * secret puzzle). Through a cursor.
 *
 * Model v2 (H2, "who knows the puzzle"): per member, in the members' order, their earliest solve of the puzzle any way -
 * solo or in any pair/team, every logged time of it (with or without seconds, suspicious or not: they have seen the
 * puzzle) - as [solved, tracked] epoch seconds, null for a guest or a member who never logged it.
 * GroupResultSetLoader::knowers() counts who of them solved it strictly before the result.
 *
 * Model v3 (GroupCorrection): the puzzle's brand, and over the registered members their solo results (not suspicious,
 * with or without seconds) strictly before the result by the as-of tuple - the fewest, the most and how many members had
 * none (one window count per player over their solo results and their pair/team results, a pair/team result first on
 * the same tuple so a solo of the very same moment is not "before"). NULL = no registered member.
 */
readonly final class GetGroupPredictionResults
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return iterable<array{id: string, team_id: string, puzzle_id: string, pieces_count: int|string, seconds_to_solve: int|string, first_attempt: bool|int|string, unboxed: bool|int|string, secret: bool|int|string, competition: bool|int|string, solved_ts: float|int|string, tracked_ts: float|int|string, members: string, member_first: string, image_log: null|float|string, brand_id: null|string, solo_min: null|int|string, solo_max: null|int|string, solo_none: null|int|string}>
     */
    public function rows(DateTimeImmutable $now): iterable
    {
        $notSecret = StatisticalInputsSql::NOT_SECRET;
        $fingerprint = PuzzleImageFingerprint::sql('p.image');

        /** @var iterable<array{id: string, team_id: string, puzzle_id: string, pieces_count: int|string, seconds_to_solve: int|string, first_attempt: bool|int|string, unboxed: bool|int|string, secret: bool|int|string, competition: bool|int|string, solved_ts: float|int|string, tracked_ts: float|int|string, members: string, member_first: string, image_log: null|float|string, brand_id: null|string, solo_min: null|int|string, solo_max: null|int|string, solo_none: null|int|string}> $rows */
        $rows = CursorRows::iterate($this->connection, "
            WITH team_members AS MATERIALIZED (
                SELECT m.team_id, json_agg(m.player_id ORDER BY m.member_key) AS members
                FROM puzzling_team_member m
                GROUP BY m.team_id
            ),
            group_puzzles AS MATERIALIZED (
                SELECT DISTINCT puzzle_id FROM puzzle_solving_time WHERE puzzling_type IN ('duo', 'team') AND puzzling_team_id IS NOT NULL
            ),
            player_first_solve AS MATERIALIZED (
                SELECT DISTINCT ON (s.player_id, s.puzzle_id) s.player_id, s.puzzle_id, s.solved, s.tracked_at
                FROM (
                    SELECT pst.player_id, pst.puzzle_id, COALESCE(pst.finished_at, pst.tracked_at) AS solved, pst.tracked_at
                    FROM puzzle_solving_time pst
                    JOIN group_puzzles gp ON gp.puzzle_id = pst.puzzle_id
                    WHERE pst.puzzling_type = 'solo' AND pst.player_id IS NOT NULL
                    UNION ALL
                    SELECT m.player_id, pst.puzzle_id, COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at
                    FROM puzzle_solving_time pst
                    JOIN group_puzzles gp ON gp.puzzle_id = pst.puzzle_id
                    JOIN puzzling_team_member m ON m.team_id = pst.puzzling_team_id
                    WHERE pst.puzzling_type IN ('duo', 'team') AND m.player_id IS NOT NULL
                ) s
                ORDER BY s.player_id, s.puzzle_id, s.solved, s.tracked_at
            ),
            group_member_rows AS MATERIALIZED (
                SELECT pst.id AS time_id, m.player_id, COALESCE(pst.finished_at, pst.tracked_at) AS solved, pst.tracked_at
                FROM puzzle_solving_time pst
                JOIN puzzling_team_member m ON m.team_id = pst.puzzling_team_id
                WHERE pst.puzzling_type IN ('duo', 'team') AND pst.suspicious = false AND pst.seconds_to_solve > 0 AND m.player_id IS NOT NULL
            ),
            member_solo AS MATERIALIZED (
                SELECT e.time_id, MIN(e.solo_before) AS solo_min, MAX(e.solo_before) AS solo_max, COUNT(*) FILTER (WHERE e.solo_before = 0) AS solo_none
                FROM (
                    SELECT s.time_id, s.is_group,
                        COUNT(*) FILTER (WHERE NOT s.is_group) OVER (PARTITION BY s.player_id ORDER BY s.solved, s.tracked_at, s.is_group DESC ROWS UNBOUNDED PRECEDING) AS solo_before
                    FROM (
                        SELECT NULL::uuid AS time_id, pst.player_id, COALESCE(pst.finished_at, pst.tracked_at) AS solved, pst.tracked_at, false AS is_group
                        FROM puzzle_solving_time pst
                        WHERE pst.puzzling_type = 'solo' AND pst.suspicious = false AND pst.player_id IN (SELECT player_id FROM group_member_rows)
                        UNION ALL
                        SELECT g.time_id, g.player_id, g.solved, g.tracked_at, true FROM group_member_rows g
                    ) s
                ) e
                WHERE e.is_group
                GROUP BY e.time_id
            ),
            team_puzzle_first AS MATERIALIZED (
                SELECT tp.team_id, tp.puzzle_id, json_agg(
                    CASE WHEN f.player_id IS NULL THEN NULL ELSE json_build_array(EXTRACT(EPOCH FROM f.solved), EXTRACT(EPOCH FROM f.tracked_at)) END
                    ORDER BY m.member_key
                ) AS member_first
                FROM (
                    SELECT DISTINCT puzzling_team_id AS team_id, puzzle_id FROM puzzle_solving_time WHERE puzzling_type IN ('duo', 'team') AND puzzling_team_id IS NOT NULL
                ) tp
                JOIN puzzling_team_member m ON m.team_id = tp.team_id
                LEFT JOIN player_first_solve f ON f.player_id = m.player_id AND f.puzzle_id = tp.puzzle_id
                GROUP BY tp.team_id, tp.puzzle_id
            )
            SELECT
                pst.id,
                pst.puzzling_team_id AS team_id,
                pst.puzzle_id,
                p.pieces_count,
                pst.seconds_to_solve,
                pst.first_attempt,
                pst.unboxed,
                NOT ({$notSecret}) AS secret,
                (pst.competition_id IS NOT NULL OR pst.competition_series_id IS NOT NULL) AS competition,
                EXTRACT(EPOCH FROM COALESCE(pst.finished_at, pst.tracked_at)) AS solved_ts,
                EXTRACT(EPOCH FROM pst.tracked_at) AS tracked_ts,
                tm.members,
                tpf.member_first,
                img.log_difficulty AS image_log,
                p.manufacturer_id AS brand_id,
                ms.solo_min,
                ms.solo_max,
                ms.solo_none
            FROM puzzle_solving_time pst
            JOIN team_members tm ON tm.team_id = pst.puzzling_team_id
            JOIN team_puzzle_first tpf ON tpf.team_id = pst.puzzling_team_id AND tpf.puzzle_id = pst.puzzle_id
            JOIN puzzle p ON p.id = pst.puzzle_id
            LEFT JOIN member_solo ms ON ms.time_id = pst.id
            LEFT JOIN puzzle_difficulty_estimate img ON img.puzzle_id = p.id AND img.image_fingerprint = {$fingerprint} AND {$notSecret}
            WHERE pst.puzzling_type IN ('duo', 'team')
                AND pst.suspicious = false
                AND pst.seconds_to_solve > 0
            ORDER BY COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at, pst.id
        ", ['now' => $now->format('Y-m-d H:i:s')]);

        return $rows;
    }
}
