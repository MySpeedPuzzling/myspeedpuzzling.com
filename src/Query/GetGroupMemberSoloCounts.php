<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * Model v3's solo volume of a pair/team result's members (GroupCorrection, docs/features/pair-team-predictions/README.md
 * "Model v3"): over its registered members, their solo results (not suspicious, with or without seconds, not an unfinished result - CountsAsSolve) strictly before
 * the result by the as-of tuple (COALESCE(finished_at, tracked_at), tracked_at) - the fewest, the most and how many
 * members had none. One window count per player over their solo results and their pair/team results, a pair/team
 * result ordered first on the same tuple so a solo of the very same moment is not "before". The same pair/team results
 * GetGroupPredictionResults reads; a result without a registered member has no row.
 *
 * Its own statement on purpose: joined into GetGroupPredictionResults' cursor, the planner (a CTE aggregate estimated at
 * 200 rows, a cursor planned for its first rows) chose a nested loop over the two CTEs - minutes instead of ~1 s.
 */
readonly final class GetGroupMemberSoloCounts
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: int}> time id => [fewest, most, members with none]
     */
    public function byTime(): array
    {
        $counts = [];
        $countsAsSolve = CountsAsSolve::condition('pst');

        foreach (
            $this->connection->iterateNumeric("
                WITH group_member_rows AS MATERIALIZED (
                    SELECT pst.id AS time_id, m.player_id, COALESCE(pst.finished_at, pst.tracked_at) AS solved, pst.tracked_at
                    FROM puzzle_solving_time pst
                    JOIN puzzling_team_member m ON m.team_id = pst.puzzling_team_id
                    WHERE pst.puzzling_type IN ('duo', 'team') AND pst.suspicious = false AND pst.seconds_to_solve > 0 AND m.player_id IS NOT NULL
                )
                SELECT e.time_id, MIN(e.solo_before), MAX(e.solo_before), COUNT(*) FILTER (WHERE e.solo_before = 0)
                FROM (
                    SELECT s.time_id, s.is_group,
                        COUNT(*) FILTER (WHERE NOT s.is_group) OVER (PARTITION BY s.player_id ORDER BY s.solved, s.tracked_at, s.is_group DESC ROWS UNBOUNDED PRECEDING) AS solo_before
                    FROM (
                        SELECT NULL::uuid AS time_id, pst.player_id, COALESCE(pst.finished_at, pst.tracked_at) AS solved, pst.tracked_at, false AS is_group
                        FROM puzzle_solving_time pst
                        WHERE pst.puzzling_type = 'solo' AND pst.suspicious = false AND {$countsAsSolve} AND pst.player_id IN (SELECT player_id FROM group_member_rows)
                        UNION ALL
                        SELECT g.time_id, g.player_id, g.solved, g.tracked_at, true FROM group_member_rows g
                    ) s
                ) e
                WHERE e.is_group
                GROUP BY e.time_id
            ") as $row
        ) {
            /** @var array{0: string, 1: int|string, 2: int|string, 3: int|string} $row */
            $counts[$row[0]] = [(int) $row[1], (int) $row[2], (int) $row[3]];
        }

        return $counts;
    }
}
