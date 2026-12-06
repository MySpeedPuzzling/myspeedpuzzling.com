<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\LeaderboardSlice;
use SpeedPuzzling\Web\Value\LeaderboardPosition;

/**
 * The window part of the Times boards' statements (GetFastestPlayers / GetFastestPairs / GetFastestGroups::window()),
 * so the three rank, cut and describe the viewer the same way (docs/features/xp-levels/ux-polish/design-spec.md §4).
 *
 * The statement first builds a CTE `BestTimes (entry_id, best_seconds)` - one row per player or pair/team of the board,
 * every filter applied; for a viewer who hides nobody it comes from a shared TimesBoardSnapshot checked against the
 * database, the changed entries and the viewer's own read live (bestTimesFromSnapshot()). board() ranks it (RANK(): equal times share the place; ROW_NUMBER() by the id keeps the order
 * stable), finds the viewer's row and keeps the rows to show in
 * `shown (entry_id, best_seconds, rank, position, total, closest_faster)`. The statement joins its details onto `shown`
 * (carrying `rank`, `position`, `total` and `closest_faster`) and ends with selectWithOwn(), whose rows slice() turns
 * into a LeaderboardSlice. Parameters: :limit, :above, :below (or :rangeFrom, :rangeTo), :milestones (milestones()) and
 * whatever the viewer condition uses.
 */
final class TimesLeaderboardSql
{
    /**
     * @param string $viewerCondition SQL on `board` - the rows that are the viewer's (their player id, or every pair/team
     *                                they are in: the best of them is theirs, like on the puzzle page)
     * @param bool $range `shown` = the positions :rangeFrom..:rangeTo and the first one (the leader's time for the gaps)
     *                    instead of the window - the rows a full board's "Show more" or gap row adds
     */
    public static function board(string $viewerCondition, bool $range = false): string
    {
        $shown = $range
            ? 'board.position BETWEEN :rangeFrom AND :rangeTo OR board.position = 1'
            : 'board.position <= :limit
        OR board.position BETWEEN own.own_position - :above AND own.own_position + :below';

        return <<<SQL
board AS MATERIALIZED (
    SELECT
        BestTimes.entry_id,
        BestTimes.best_seconds,
        RANK() OVER (ORDER BY BestTimes.best_seconds) AS rank,
        ROW_NUMBER() OVER (ORDER BY BestTimes.best_seconds, BestTimes.entry_id) AS position,
        COUNT(*) OVER () AS total,
        -- The closest faster time - right above a row even when that row is not shown (the viewer's rows after a gap)
        MAX(BestTimes.best_seconds) OVER (ORDER BY BestTimes.best_seconds RANGE BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) AS closest_faster
    FROM BestTimes
),
-- MATERIALIZED: computed once whatever the number of references - an inlined CTE joined ON TRUE re-scans the whole
-- board per row (the trap that made the Level board quadratic, 2026-10-11)
own AS MATERIALIZED (
    SELECT
        board.position AS own_position,
        board.rank AS own_rank,
        board.best_seconds AS own_value,
        board.total AS board_total,
        (SELECT COUNT(*) FROM board behind WHERE behind.best_seconds > board.best_seconds) AS rows_behind,
        (SELECT json_object_agg(m.position, m.best_seconds) FROM board m WHERE m.position = ANY(CAST(:milestones AS int[]))) AS milestone_values
    FROM board
    WHERE {$viewerCondition}
    ORDER BY board.position
    LIMIT 1
),
shown AS (
    SELECT board.*
    FROM board
    LEFT JOIN own ON TRUE
    WHERE {$shown}
)
SQL;
    }

    /**
     * The body of `BestTimes` from a TimesBoardSnapshot (parameters :snapshotEntries, :snapshotSeconds, :snapshotTimes,
     * :snapshotSince). Every snapshot entry is checked against the database now:
     *  - its stored best time (by id) must still be that entry's ($stillBest on `cur` and `snapshot`) with the same
     *    seconds and not waiting for verification - otherwise the entry is fresh (deleted, edited, marked, moved to
     *    another player or team);
     *  - it must still stand on the board ($onBoard on `kept.entry_id`: who may be listed, the country) - the same rule
     *    the live statement applies, so a player turning private is gone at once.
     * Fresh entries - a time saved since the snapshot ($freshEntries: `tracked_at` after :snapshotSince, plus the
     * viewer's own), or a stored best that changed - are read live by $freshBestTimes: the board's own BestTimes
     * narrowed to `fresh.entry_id`, one LATERAL per entry, so each reads its own times by index. What stays unseen
     * until the next build (their stored best still checks out): somebody else's time saved with an older `tracked_at`
     * (imports, claims), another of their times edited to faster than the stored best or cleared of its verification
     * mark, and their stored best moved to a puzzle of another piece count (it still counts on this board; its row,
     * which needs a time of the piece count, is left out).
     *
     * @param string $freshEntries SQL returning `entry_id` of the fresh entries (duplicates allowed: made distinct here)
     */
    public static function bestTimesFromSnapshot(string $stillBest, string $freshEntries, string $onBoard, string $freshBestTimes): string
    {
        return <<<SQL
    WITH snapshot AS MATERIALIZED (
        SELECT *
        FROM unnest(CAST(:snapshotEntries AS uuid[]), CAST(:snapshotSeconds AS int[]), CAST(:snapshotTimes AS uuid[]))
            AS snapshot(entry_id, best_seconds, time_id)
    ),
    -- One primary key lookup per entry: a scalar subquery (as a join or an EXISTS the planner hashed every time of the
    -- table instead). Production 2026-12-05: ~25 ms for 7,000 entries
    checked AS MATERIALIZED (
        SELECT
            snapshot.entry_id,
            snapshot.best_seconds,
            (
                SELECT cur.id
                FROM puzzle_solving_time cur
                WHERE cur.id = snapshot.time_id
                    AND cur.seconds_to_solve = snapshot.best_seconds
                    AND cur.suspicious = false
                    AND {$stillBest}
            ) IS NOT NULL AS unchanged
        FROM snapshot
    ),
    fresh AS MATERIALIZED (
        SELECT DISTINCT changed.entry_id
        FROM (
            {$freshEntries}
            UNION ALL
            SELECT checked.entry_id FROM checked WHERE checked.unchanged = false
        ) changed
    )
    SELECT kept.entry_id, kept.best_seconds
    FROM checked kept
    WHERE kept.unchanged
        AND kept.entry_id NOT IN (SELECT fresh.entry_id FROM fresh)
        AND {$onBoard}
    UNION ALL
    SELECT live.entry_id, live.best_seconds
    FROM fresh
    CROSS JOIN LATERAL (
        {$freshBestTimes}
    ) live
SQL;
    }

    /**
     * The body of `BestTimes` from a TimesBoardSnapshot this request has just built (parameters :snapshotEntries,
     * :snapshotSeconds): its best times are current, so only who stands on the board ($onBoard on `kept.entry_id`)
     * is decided - no check of the stored bests, nothing fresh to read
     */
    public static function bestTimesFromNewSnapshot(string $onBoard): string
    {
        return <<<SQL
    SELECT kept.entry_id, kept.best_seconds
    FROM unnest(CAST(:snapshotEntries AS uuid[]), CAST(:snapshotSeconds AS int[])) AS kept(entry_id, best_seconds)
    WHERE {$onBoard}
SQL;
    }

    /**
     * The final SELECT: every row of $detailCte (which carries `rank`, `position` and `total` from `shown`) with the
     * viewer's columns - and one row of the viewer's columns alone when there is no row to show
     */
    public static function selectWithOwn(string $detailCte): string
    {
        return <<<SQL
SELECT {$detailCte}.*, own.own_position, own.own_rank, own.own_value, own.board_total, own.rows_behind, own.milestone_values
FROM (SELECT 1) AS anchor
LEFT JOIN own ON TRUE
LEFT JOIN {$detailCte} ON TRUE
ORDER BY {$detailCte}.position
SQL;
    }

    public static function milestones(): string
    {
        return '{' . implode(',', LeaderboardPosition::RANK_MILESTONES) . '}';
    }

    /**
     * @template T of object
     * @param list<array<string, mixed>> $rows
     * @param callable(array<string, mixed>): T $hydrate
     * @return LeaderboardSlice<T>
     */
    public static function slice(array $rows, callable $hydrate): LeaderboardSlice
    {
        $items = [];
        $ranks = [];
        $positions = [];
        $closestFaster = [];
        $total = 0;

        foreach ($rows as $row) {
            if (!is_numeric($row['position'] ?? null)) {
                continue;
            }

            $items[] = $hydrate($row);
            $ranks[] = self::int($row['rank']);
            $positions[] = self::int($row['position']) - 1;
            $closestFaster[] = is_numeric($row['closest_faster'] ?? null) ? (int) $row['closest_faster'] : null;
            $total = self::int($row['total']);
        }

        $first = $rows[0] ?? null;

        if ($first === null || !is_numeric($first['own_rank'] ?? null)) {
            return new LeaderboardSlice($items, $ranks, $positions, $total, null, null, $closestFaster);
        }

        $milestoneValues = [];
        $decoded = is_string($first['milestone_values']) ? json_decode($first['milestone_values'], true) : null;

        foreach (is_array($decoded) ? $decoded : [] as $position => $value) {
            $milestoneValues[(int) $position] = is_numeric($value) ? (int) $value : null;
        }

        $viewerPosition = LeaderboardPosition::describe(
            rank: self::int($first['own_rank']),
            total: self::int($first['board_total']),
            ownValue: self::int($first['own_value']),
            milestoneValues: $milestoneValues,
            higherIsBetter: false,
            rowsBehind: self::int($first['rows_behind']),
        );

        return new LeaderboardSlice($items, $ranks, $positions, $total, self::int($first['own_position']) - 1, $viewerPosition, $closestFaster);
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
