<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Community;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\CountsAsSolve;
use SpeedPuzzling\Web\Value\CommunityPeriod;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\PiecesRange;

/**
 * Rebuilds community_player_stats, community_scope_stats (docs/features/players-page/README.md) and
 * community_period_stats (the Community page's facts, docs/features/home-feed/phase-1-community.md).
 *
 * Native SQL on purpose: these are derived read models over every player and every result, rebuilt as one bulk
 * statement each - loading 11k players and half a million results as objects is exactly what the rule's bulk
 * exception is for. Player rows are only rewritten when a value changed, so a quiet quarter of an hour writes almost
 * nothing.
 */
readonly final class CommunityStatsCalculator
{
    public const int MONTHS = 12;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array{players: int, scopes: int, periods: int}
     */
    public function recalculate(DateTimeImmutable $now): array
    {
        $players = $this->recalculatePlayers($now);
        $scopes = $this->recalculateScopes($now);
        // After the players: the period facts read their activity counts (who was active in a period)
        $periods = $this->recalculatePeriods($now);

        return ['players' => $players, 'scopes' => $scopes, 'periods' => $periods];
    }

    /**
     * The results of every player: their own tracked times and every pair/team time they are a registered member of,
     * each once. Unfinished competition results (pieces placed, no time) are carried with their `pieces_placed`: they
     * are no solves - every count filters CountsAsSolve - but their pieces placed were puzzled (pieces totals and
     * milestones). Suspicious results stay out (docs/features/suspicious-times.md). A tracker-less result (an event
     * import, `player_id` NULL) gives a row without a player in the first branch and one row for each registered
     * (claimed) member in the second - as the member's profile already shows it.
     */
    public static function resultsSql(string $nowParameter = ':now'): string
    {
        return <<<SQL
SELECT
    t.id AS time_id,
    t.player_id,
    t.puzzle_id,
    t.puzzling_type,
    t.seconds_to_solve,
    LEAST(COALESCE(t.finished_at, t.tracked_at), {$nowParameter}::timestamp) AS solved_at,
    -- The same moment for what needs a real day (the last 7 / 30 / 60 days, a moment) and for what needs a real month
    -- (this month, the monthly counts): NULL - in no such window - for a result known to its month or year only,
    -- resp. to its year only. Such a result stands on the first day of its period (date-precision.md)
    CASE WHEN t.finished_at_precision IS NULL THEN LEAST(COALESCE(t.finished_at, t.tracked_at), {$nowParameter}::timestamp) END AS day_at,
    CASE WHEN t.finished_at_precision IS DISTINCT FROM 'year' THEN LEAST(COALESCE(t.finished_at, t.tracked_at), {$nowParameter}::timestamp) END AS month_at,
    t.tracked_at,
    t.pieces_placed
FROM puzzle_solving_time t
WHERE t.suspicious = false

UNION ALL

SELECT
    t.id,
    member.player_id,
    t.puzzle_id,
    t.puzzling_type,
    NULL,
    LEAST(COALESCE(t.finished_at, t.tracked_at), {$nowParameter}::timestamp),
    CASE WHEN t.finished_at_precision IS NULL THEN LEAST(COALESCE(t.finished_at, t.tracked_at), {$nowParameter}::timestamp) END,
    CASE WHEN t.finished_at_precision IS DISTINCT FROM 'year' THEN LEAST(COALESCE(t.finished_at, t.tracked_at), {$nowParameter}::timestamp) END,
    t.tracked_at,
    t.pieces_placed
FROM puzzle_solving_time t
CROSS JOIN LATERAL (
    SELECT DISTINCT (elem ->> 'player_id')::uuid AS player_id
    FROM json_array_elements(t.team -> 'puzzlers') AS elem
    WHERE elem ->> 'player_id' IS NOT NULL AND elem ->> 'player_id' <> ''
) member
WHERE t.team IS NOT NULL
    -- IS DISTINCT FROM: a tracker-less (imported) result credits every registered member it names
    AND member.player_id IS DISTINCT FROM t.player_id
    AND t.suspicious = false
SQL;
    }

    private function recalculatePlayers(DateTimeImmutable $now): int
    {
        $monthStart = $now->modify('first day of this month')->setTime(0, 0);
        $parameters = [
            'now' => self::format($now),
            'd7' => self::format($now->modify('-7 days')),
            'd30' => self::format($now->modify('-30 days')),
            'd60' => self::format($now->modify('-60 days')),
            'thisMonth' => self::format($monthStart),
            'lastMonth' => self::format($monthStart->modify('-1 month')),
        ];

        // An unfinished result is not a solve, but its pieces placed were puzzled (CountsAsSolve)
        $solve = CountsAsSolve::condition('r');
        $pieces = CountsAsSolve::piecesPuzzled('r', 'z.pieces_count');
        // Solo = the player's own solo time; a pair/team time is never solo, also for its members
        $isSolo = "r.puzzling_type = 'solo'";
        // 500 and 1000 are the piece-count classes (495-505, 990-1010), like in every filter
        $is500 = PiecesRange::sqlWithinClasses('z.pieces_count', [500]);
        $is1000 = PiecesRange::sqlWithinClasses('z.pieces_count', [1000]);

        $monthly = [];
        for ($i = self::MONTHS - 1; $i >= 0; $i--) {
            $from = $monthStart->modify(sprintf('-%d months', $i));
            $parameters['m' . $i] = self::format($from);
            $monthly[] = $i === 0
                ? "COUNT(*) FILTER (WHERE {$solve} AND r.month_at >= :m0)"
                : sprintf('COUNT(*) FILTER (WHERE %s AND r.month_at >= :m%d AND r.month_at < :m%d)', $solve, $i, $i - 1);
        }
        $monthlySql = 'jsonb_build_array(' . implode(', ', $monthly) . ')';
        $emptyMonths = 'jsonb_build_array(' . implode(', ', array_fill(0, self::MONTHS, '0')) . ')';
        $results = self::resultsSql();

        $columns = [
            'solved_total', 'pieces_total', 'solves7d', 'pieces7d', 'solves30d', 'solves_prev30d',
            'solves_this_month', 'pieces_this_month', 'solves_last_month', 'pieces_last_month',
            'pieces30d', 'solo_solves7d', 'solo_pieces7d', 'solo_solves30d', 'solo_pieces30d',
            'solo_solves_last_month', 'solo_pieces_last_month', 'solo_solved_total', 'solo_pieces_total',
            'best500_seconds', 'best1000_seconds', 'median500_seconds', 'median1000_seconds', 'first_solved_at', 'last_solved_at', 'monthly_solves', 'favorites_count',
        ];
        $updates = implode(', ', array_map(static fn (string $c): string => "{$c} = EXCLUDED.{$c}", $columns));
        $current = implode(', ', array_map(static fn (string $c): string => "community_player_stats.{$c}", $columns));
        $excluded = implode(', ', array_map(static fn (string $c): string => "EXCLUDED.{$c}", $columns));

        $sql = <<<SQL
INSERT INTO community_player_stats (
    player_id, solved_total, pieces_total, solves7d, pieces7d, solves30d, solves_prev30d,
    solves_this_month, pieces_this_month, solves_last_month, pieces_last_month,
    pieces30d, solo_solves7d, solo_pieces7d, solo_solves30d, solo_pieces30d,
    solo_solves_last_month, solo_pieces_last_month, solo_solved_total, solo_pieces_total,
    best500_seconds, best1000_seconds, median500_seconds, median1000_seconds, first_solved_at, last_solved_at,
    monthly_solves, favorites_count, computed_at
)
WITH results AS ({$results}),
per_player AS (
    SELECT
        r.player_id,
        COUNT(*) FILTER (WHERE {$solve}) AS solved_total,
        COALESCE(SUM({$pieces}), 0) AS pieces_total,
        COUNT(*) FILTER (WHERE {$solve} AND r.day_at >= :d7) AS solves7d,
        COALESCE(SUM({$pieces}) FILTER (WHERE r.day_at >= :d7), 0) AS pieces7d,
        COUNT(*) FILTER (WHERE {$solve} AND r.day_at >= :d30) AS solves30d,
        COUNT(*) FILTER (WHERE {$solve} AND r.day_at >= :d60 AND r.day_at < :d30) AS solves_prev30d,
        COUNT(*) FILTER (WHERE {$solve} AND r.month_at >= :thisMonth) AS solves_this_month,
        COALESCE(SUM({$pieces}) FILTER (WHERE r.month_at >= :thisMonth), 0) AS pieces_this_month,
        COUNT(*) FILTER (WHERE {$solve} AND r.month_at >= :lastMonth AND r.month_at < :thisMonth) AS solves_last_month,
        COALESCE(SUM({$pieces}) FILTER (WHERE r.month_at >= :lastMonth AND r.month_at < :thisMonth), 0) AS pieces_last_month,
        COALESCE(SUM({$pieces}) FILTER (WHERE r.day_at >= :d30), 0) AS pieces30d,
        COUNT(*) FILTER (WHERE {$solve} AND {$isSolo} AND r.day_at >= :d7) AS solo_solves7d,
        COALESCE(SUM({$pieces}) FILTER (WHERE {$isSolo} AND r.day_at >= :d7), 0) AS solo_pieces7d,
        COUNT(*) FILTER (WHERE {$solve} AND {$isSolo} AND r.day_at >= :d30) AS solo_solves30d,
        COALESCE(SUM({$pieces}) FILTER (WHERE {$isSolo} AND r.day_at >= :d30), 0) AS solo_pieces30d,
        COUNT(*) FILTER (WHERE {$solve} AND {$isSolo} AND r.month_at >= :lastMonth AND r.month_at < :thisMonth) AS solo_solves_last_month,
        COALESCE(SUM({$pieces}) FILTER (WHERE {$isSolo} AND r.month_at >= :lastMonth AND r.month_at < :thisMonth), 0) AS solo_pieces_last_month,
        COUNT(*) FILTER (WHERE {$solve} AND {$isSolo}) AS solo_solved_total,
        COALESCE(SUM({$pieces}) FILTER (WHERE {$isSolo}), 0) AS solo_pieces_total,
        MIN(r.seconds_to_solve) FILTER (WHERE r.puzzling_type = 'solo' AND {$is500}) AS best500_seconds,
        MIN(r.seconds_to_solve) FILTER (WHERE r.puzzling_type = 'solo' AND {$is1000}) AS best1000_seconds,
        ROUND(percentile_cont(0.5) WITHIN GROUP (ORDER BY r.seconds_to_solve) FILTER (WHERE r.puzzling_type = 'solo' AND {$is500}))::int AS median500_seconds,
        ROUND(percentile_cont(0.5) WITHIN GROUP (ORDER BY r.seconds_to_solve) FILTER (WHERE r.puzzling_type = 'solo' AND {$is1000}))::int AS median1000_seconds,
        MIN(r.solved_at) FILTER (WHERE {$solve}) AS first_solved_at,
        MAX(r.solved_at) FILTER (WHERE {$solve}) AS last_solved_at,
        {$monthlySql} AS monthly_solves
    FROM results r
    JOIN puzzle z ON z.id = r.puzzle_id
    GROUP BY r.player_id
),
favorites AS (
    SELECT favorite.id::uuid AS player_id, COUNT(*) AS favorites_count
    FROM player follower
    CROSS JOIN LATERAL json_array_elements_text(follower.favorite_players) AS favorite(id)
    WHERE favorite.id ~ '^[0-9a-fA-F-]{36}$'
    GROUP BY 1
)
SELECT
    p.id,
    COALESCE(pp.solved_total, 0),
    COALESCE(pp.pieces_total, 0),
    COALESCE(pp.solves7d, 0),
    COALESCE(pp.pieces7d, 0),
    COALESCE(pp.solves30d, 0),
    COALESCE(pp.solves_prev30d, 0),
    COALESCE(pp.solves_this_month, 0),
    COALESCE(pp.pieces_this_month, 0),
    COALESCE(pp.solves_last_month, 0),
    COALESCE(pp.pieces_last_month, 0),
    COALESCE(pp.pieces30d, 0),
    COALESCE(pp.solo_solves7d, 0),
    COALESCE(pp.solo_pieces7d, 0),
    COALESCE(pp.solo_solves30d, 0),
    COALESCE(pp.solo_pieces30d, 0),
    COALESCE(pp.solo_solves_last_month, 0),
    COALESCE(pp.solo_pieces_last_month, 0),
    COALESCE(pp.solo_solved_total, 0),
    COALESCE(pp.solo_pieces_total, 0),
    pp.best500_seconds,
    pp.best1000_seconds,
    pp.median500_seconds,
    pp.median1000_seconds,
    pp.first_solved_at,
    pp.last_solved_at,
    COALESCE(pp.monthly_solves, {$emptyMonths}),
    COALESCE(f.favorites_count, 0),
    :now
FROM player p
LEFT JOIN per_player pp ON pp.player_id = p.id
LEFT JOIN favorites f ON f.player_id = p.id
ON CONFLICT (player_id) DO UPDATE SET {$updates}, computed_at = EXCLUDED.computed_at
WHERE ({$current}) IS DISTINCT FROM ({$excluded})
SQL;

        return (int) $this->database->executeStatement($sql, $parameters);
    }

    private function recalculateScopes(DateTimeImmutable $now): int
    {
        $monthly = [];
        for ($i = 0; $i < self::MONTHS; $i++) {
            $monthly[] = "COALESCE(SUM((s.monthly_solves ->> {$i})::int), 0)";
        }
        $monthlySql = 'jsonb_build_array(' . implode(', ', $monthly) . ')';

        // GROUPING SETS: one row per country plus the grand total, which is the world (players without a country
        // included). Players without a country also form a NULL group of their own - left out by the WHERE.
        $sql = <<<SQL
INSERT INTO community_scope_stats (
    scope, registered_players, active30d, solves30d, solves_prev30d, active_this_month, pieces_this_month,
    active_last_month, pieces_last_month, median_best500_seconds, puzzlers_with500, monthly_solves, new_faces14d,
    computed_at
)
SELECT * FROM (
    SELECT
        CASE WHEN GROUPING(p.country) = 1 THEN 'world' ELSE LOWER(p.country) END AS scope,
        COUNT(*) AS registered_players,
        COUNT(*) FILTER (WHERE s.solves30d > 0) AS active30d,
        COALESCE(SUM(s.solves30d), 0) AS solves30d,
        COALESCE(SUM(s.solves_prev30d), 0) AS solves_prev30d,
        COUNT(*) FILTER (WHERE s.solves_this_month > 0) AS active_this_month,
        COALESCE(SUM(s.pieces_this_month), 0) AS pieces_this_month,
        COUNT(*) FILTER (WHERE s.solves_last_month > 0) AS active_last_month,
        COALESCE(SUM(s.pieces_last_month), 0) AS pieces_last_month,
        ROUND(percentile_cont(0.5) WITHIN GROUP (ORDER BY s.best500_seconds))::int AS median_best500_seconds,
        COUNT(s.best500_seconds) AS puzzlers_with500,
        {$monthlySql} AS monthly_solves,
        COUNT(*) FILTER (WHERE p.registered_at >= :d14 AND p.is_private = false AND s.solved_total > 0) AS new_faces14d,
        :now::timestamp AS computed_at
    FROM player p
    JOIN community_player_stats s ON s.player_id = p.id
    GROUP BY GROUPING SETS ((p.country), ())
    HAVING GROUPING(p.country) = 1 OR (p.country IS NOT NULL AND p.country <> '' AND LENGTH(p.country) <= 10)
) scopes
ON CONFLICT (scope) DO UPDATE SET
    registered_players = EXCLUDED.registered_players,
    active30d = EXCLUDED.active30d,
    solves30d = EXCLUDED.solves30d,
    solves_prev30d = EXCLUDED.solves_prev30d,
    active_this_month = EXCLUDED.active_this_month,
    pieces_this_month = EXCLUDED.pieces_this_month,
    active_last_month = EXCLUDED.active_last_month,
    pieces_last_month = EXCLUDED.pieces_last_month,
    median_best500_seconds = EXCLUDED.median_best500_seconds,
    puzzlers_with500 = EXCLUDED.puzzlers_with500,
    monthly_solves = EXCLUDED.monthly_solves,
    new_faces14d = EXCLUDED.new_faces14d,
    computed_at = EXCLUDED.computed_at
SQL;

        $parameters = [
            'now' => self::format($now),
            'd14' => self::format($now->modify('-14 days')),
        ];

        $written = (int) $this->database->executeStatement($sql, $parameters);

        // A country nobody lives in any more (everyone moved or left) must not keep a stale row
        $this->database->executeStatement(
            'DELETE FROM community_scope_stats WHERE computed_at < :now',
            ['now' => self::format($now)],
        );

        return $written;
    }

    /**
     * The facts of every scope (the world and each country) for each CommunityPeriod - community_period_stats.
     *
     * "Each result once": the world counts every result from the result row itself (tracker-less imported results
     * too, a pair's result once); a country counts a result once when its tracker or any registered member lives there,
     * with the result's own pieces and time. People counts (who was active, new puzzlers) are per person and come from
     * the just rebuilt community_player_stats and the player table.
     *
     * The table is small (scopes x 4), so every row is upserted and its computed_at bumped; rows of a scope that is
     * gone are deleted afterwards (the community_scope_stats pattern).
     */
    private function recalculatePeriods(DateTimeImmutable $now): int
    {
        $windows = [];
        $parameters = ['now' => self::format($now)];

        foreach (CommunityPeriod::cases() as $period) {
            $window = $period->window($now);
            $parameters[$period->value . 'Start'] = $window['start'] === null ? null : self::format($window['start']);
            // The previous window of the same length ends where this one starts (the deltas); All time has none. It is
            // counted as the page showed it one period ago (PrevAsOf: only results logged by then) - people log a result
            // days after they finished it, so the previous window as known today has had a period longer to fill up
            // than the current one, and every arrow would point down
            if ($window['start'] !== null) {
                $parameters[$period->value . 'PrevStart'] = self::format(match ($period) {
                    CommunityPeriod::Week => $window['start']->modify(sprintf('-%d days', CommunityPeriod::WEEK_DAYS)),
                    CommunityPeriod::Month => $window['start']->modify(sprintf('-%d days', CommunityPeriod::MONTH_DAYS)),
                    default => $window['start']->modify('-1 month'),
                });
                $parameters[$period->value . 'PrevAsOf'] = self::format(match ($period) {
                    CommunityPeriod::Week, CommunityPeriod::Month => $window['start'],
                    default => $now->modify('-1 month'),
                });
            }
            $parameters[$period->value . 'End'] = self::format($window['end']);
            $windows[] = sprintf(
                "('%s', CAST(:%sStart AS timestamp), CAST(:%sEnd AS timestamp))",
                $period->value,
                $period->value,
                $period->value,
            );
        }

        $windowsSql = implode(",\n        ", $windows);

        // The main time zone of every country - a country's busiest day is its own calendar day, the world's is UTC
        $zones = [];
        foreach (CountryCode::cases() as $country) {
            $zones[] = sprintf("('%s', '%s')", $country->name, $country->defaultTimezone());
        }
        $zonesSql = implode(', ', $zones);

        $solve = CountsAsSolve::condition('t');
        $pieces = CountsAsSolve::piecesPuzzled('t', 'z.pieces_count');
        $seconds = CountsAsSolve::secondsPuzzled('t');
        $validCountry = "p.country IS NOT NULL AND p.country <> '' AND LENGTH(p.country) <= 10";

        // Every result in each scope it belongs to: the world once, each country of its people once
        $scoped = <<<SQL
(
        SELECT 'world' AS scope, r.* FROM results r
        UNION ALL
        SELECT m.scope, r.* FROM members m JOIN results r ON r.time_id = m.time_id
    )
SQL;

        // The same for the recent results only (the per-day breakdown)
        $scopedRecent = <<<SQL
(
        SELECT 'world' AS scope, r.* FROM recent r
        UNION ALL
        SELECT m.scope, r.* FROM members m JOIN recent r ON r.time_id = m.time_id
    )
SQL;

        // Per period: puzzles finished, pieces placed and seconds on the clock
        $inWeek = 's.day_at >= :weekStart';
        $inMonth = 's.day_at >= :monthStart';
        $inLastMonth = 's.month_at >= :last_monthStart AND s.month_at < :last_monthEnd';
        // The previous windows (the deltas)
        $inPrevWeek = 's.day_at >= :weekPrevStart AND s.day_at < :weekStart AND s.tracked_at <= :weekPrevAsOf';
        $inPrevMonth = 's.day_at >= :monthPrevStart AND s.day_at < :monthStart AND s.tracked_at <= :monthPrevAsOf';
        $inPrevLastMonth = 's.month_at >= :last_monthPrevStart AND s.month_at < :last_monthStart AND s.tracked_at <= :last_monthPrevAsOf';
        // The same for the people of the previous windows
        $inPrevWeekX = 'x.day_at >= :weekPrevStart AND x.day_at < :weekStart AND x.tracked_at <= :weekPrevAsOf';
        $inPrevMonthX = 'x.day_at >= :monthPrevStart AND x.day_at < :monthStart AND x.tracked_at <= :monthPrevAsOf';
        $inPrevLastMonthX = 'x.month_at >= :last_monthPrevStart AND x.month_at < :last_monthStart AND x.tracked_at <= :last_monthPrevAsOf';

        $sql = <<<SQL
INSERT INTO community_period_stats (
    scope, period, period_start, period_end, puzzles, pieces, seconds, puzzlers, countries, new_puzzlers,
    busiest_day, busiest_weekday, busiest_puzzles, favourite_pieces, favourite_pieces_puzzles, country_rank, computed_at,
    prev_puzzles, prev_pieces, prev_seconds, prev_puzzlers, prev_countries, prev_new_puzzlers
)
WITH windows (period, start_at, end_at) AS (
    VALUES
        {$windowsSql}
),
zones (scope, zone) AS (
    VALUES ('world', 'UTC'), {$zonesSql}
),
scopes AS (
    SELECT 'world'::varchar AS scope
    UNION
    SELECT DISTINCT LOWER(p.country) FROM player p WHERE {$validCountry}
),
-- One row per result: what it puts into the facts, from the result itself
results AS MATERIALIZED (
    SELECT
        t.id AS time_id,
        {$solve} AS is_solve,
        {$pieces} AS pieces,
        COALESCE({$seconds}, 0) AS seconds,
        z.pieces_count,
        LEAST(COALESCE(t.finished_at, t.tracked_at), :now::timestamp) AS solved_at,
        -- In no 7/30-day window when known to its month or year only; in no month when known to its year only
        CASE WHEN t.finished_at_precision IS NULL THEN LEAST(COALESCE(t.finished_at, t.tracked_at), :now::timestamp) END AS day_at,
        CASE WHEN t.finished_at_precision IS DISTINCT FROM 'year' THEN LEAST(COALESCE(t.finished_at, t.tracked_at), :now::timestamp) END AS month_at,
        -- finished_at is a calendar day and is never converted (player-timezone.md); only tracked_at is a moment
        t.finished_at::date AS finished_day,
        t.tracked_at,
        -- Who was there (the previous windows' people): the tracker, and whether registered members may be named
        t.player_id AS tracker_id,
        t.team IS NOT NULL AS has_team
    FROM puzzle_solving_time t
    JOIN puzzle z ON z.id = t.puzzle_id
    WHERE t.suspicious = false
),
-- The finished results the per-day breakdown looks at: known to their day, since (a day before, for the time zones)
-- the start of last month - the busiest day must not re-expand every result of every scope
recent AS MATERIALIZED (
    SELECT r.*
    FROM results r
    WHERE r.is_solve AND r.day_at IS NOT NULL AND r.day_at >= CAST(:last_monthStart AS timestamp) - interval '1 day'
),
-- The countries of a result: its tracker's and every registered member's, each country once per result
members AS MATERIALIZED (
    SELECT DISTINCT person.time_id, LOWER(p.country) AS scope
    FROM (
        SELECT t.id AS time_id, t.player_id
        FROM puzzle_solving_time t
        WHERE t.suspicious = false AND t.player_id IS NOT NULL
        UNION ALL
        SELECT t.id, (elem ->> 'player_id')::uuid
        FROM puzzle_solving_time t
        CROSS JOIN LATERAL json_array_elements(t.team -> 'puzzlers') AS elem
        WHERE t.suspicious = false AND t.team IS NOT NULL
            AND elem ->> 'player_id' IS NOT NULL AND elem ->> 'player_id' <> ''
    ) person
    JOIN player p ON p.id = person.player_id
    WHERE {$validCountry}
),
-- Puzzles per scope and piece count: the totals sum it up, the favourite piece count picks from it
by_pieces AS (
    SELECT
        s.scope,
        s.pieces_count,
        COUNT(*) FILTER (WHERE s.is_solve AND {$inWeek}) AS week_puzzles,
        COALESCE(SUM(s.pieces) FILTER (WHERE {$inWeek}), 0) AS week_pieces,
        COALESCE(SUM(s.seconds) FILTER (WHERE {$inWeek}), 0) AS week_seconds,
        COUNT(*) FILTER (WHERE s.is_solve AND {$inMonth}) AS month_puzzles,
        COALESCE(SUM(s.pieces) FILTER (WHERE {$inMonth}), 0) AS month_pieces,
        COALESCE(SUM(s.seconds) FILTER (WHERE {$inMonth}), 0) AS month_seconds,
        COUNT(*) FILTER (WHERE s.is_solve AND {$inLastMonth}) AS last_month_puzzles,
        COALESCE(SUM(s.pieces) FILTER (WHERE {$inLastMonth}), 0) AS last_month_pieces,
        COALESCE(SUM(s.seconds) FILTER (WHERE {$inLastMonth}), 0) AS last_month_seconds,
        COUNT(*) FILTER (WHERE s.is_solve AND {$inPrevWeek}) AS week_prev_puzzles,
        COALESCE(SUM(s.pieces) FILTER (WHERE {$inPrevWeek}), 0) AS week_prev_pieces,
        COALESCE(SUM(s.seconds) FILTER (WHERE {$inPrevWeek}), 0) AS week_prev_seconds,
        COUNT(*) FILTER (WHERE s.is_solve AND {$inPrevMonth}) AS month_prev_puzzles,
        COALESCE(SUM(s.pieces) FILTER (WHERE {$inPrevMonth}), 0) AS month_prev_pieces,
        COALESCE(SUM(s.seconds) FILTER (WHERE {$inPrevMonth}), 0) AS month_prev_seconds,
        COUNT(*) FILTER (WHERE s.is_solve AND {$inPrevLastMonth}) AS last_month_prev_puzzles,
        COALESCE(SUM(s.pieces) FILTER (WHERE {$inPrevLastMonth}), 0) AS last_month_prev_pieces,
        COALESCE(SUM(s.seconds) FILTER (WHERE {$inPrevLastMonth}), 0) AS last_month_prev_seconds,
        COUNT(*) FILTER (WHERE s.is_solve) AS all_time_puzzles,
        COALESCE(SUM(s.pieces), 0) AS all_time_pieces,
        COALESCE(SUM(s.seconds), 0) AS all_time_seconds,
        MIN(s.solved_at) FILTER (WHERE s.is_solve) AS first_solved_at
    FROM {$scoped} s
    GROUP BY s.scope, s.pieces_count
),
per_period AS (
    SELECT b.scope, v.period, v.puzzles, v.pieces, v.seconds, v.prev_puzzles, v.prev_pieces, v.prev_seconds, b.pieces_count
    FROM by_pieces b
    CROSS JOIN LATERAL (
        VALUES
            ('week', b.week_puzzles, b.week_pieces, b.week_seconds, b.week_prev_puzzles, b.week_prev_pieces, b.week_prev_seconds),
            ('month', b.month_puzzles, b.month_pieces, b.month_seconds, b.month_prev_puzzles, b.month_prev_pieces, b.month_prev_seconds),
            ('last_month', b.last_month_puzzles, b.last_month_pieces, b.last_month_seconds, b.last_month_prev_puzzles, b.last_month_prev_pieces, b.last_month_prev_seconds),
            ('all_time', b.all_time_puzzles, b.all_time_pieces, b.all_time_seconds, NULL, NULL, NULL)
    ) v(period, puzzles, pieces, seconds, prev_puzzles, prev_pieces, prev_seconds)
),
totals AS (
    SELECT
        pp.scope,
        pp.period,
        SUM(pp.puzzles) AS puzzles,
        SUM(pp.pieces) AS pieces,
        SUM(pp.seconds) AS seconds,
        SUM(pp.prev_puzzles) AS prev_puzzles,
        SUM(pp.prev_pieces) AS prev_pieces,
        SUM(pp.prev_seconds) AS prev_seconds
    FROM per_period pp
    GROUP BY pp.scope, pp.period
),
first_solved AS (
    SELECT b.scope, MIN(b.first_solved_at) AS first_solved_at
    FROM by_pieces b
    GROUP BY b.scope
),
favourite AS (
    SELECT DISTINCT ON (pp.scope, pp.period) pp.scope, pp.period, pp.pieces_count, pp.puzzles
    FROM per_period pp
    WHERE pp.puzzles > 0
    ORDER BY pp.scope, pp.period, pp.puzzles DESC, pp.pieces_count
),
ranks AS (
    SELECT t.scope, t.period, RANK() OVER (PARTITION BY t.period ORDER BY t.puzzles DESC) AS country_rank
    FROM totals t
    WHERE t.scope <> 'world' AND t.puzzles > 0
),
-- Puzzles per calendar day of the scope: a result's own finished day as entered (never converted), a result without
-- one on its tracked moment's day in the scope's time zone (the world's is UTC). Only results known to their day count
-- - an import known to its month stands on the 1st and must not make that weekday the busiest (date-precision.md).
-- Week: the busiest date of the last 7 days. Month: the busiest weekday of the last 28 full days (every weekday
-- exactly 4 times, today left out as it is not over). Last month: the busiest weekday of the closed calendar month.
by_day AS (
    SELECT
        d.scope,
        d.day,
        COUNT(*) FILTER (WHERE d.in_week) AS week_puzzles,
        COUNT(*) FILTER (WHERE d.day >= CAST(:monthEnd AS date) - 28 AND d.day < CAST(:monthEnd AS date)) AS month_puzzles,
        COUNT(*) FILTER (WHERE d.day >= CAST(:last_monthStart AS date) AND d.day < CAST(:last_monthEnd AS date)) AS last_month_puzzles
    FROM (
        SELECT
            s.scope,
            s.day_at >= :weekStart AS in_week,
            COALESCE(s.finished_day, ((s.tracked_at AT TIME ZONE 'UTC') AT TIME ZONE COALESCE(zones.zone, 'UTC'))::date) AS day
        FROM {$scopedRecent} s
        LEFT JOIN zones ON zones.scope = s.scope
    ) d
    WHERE d.in_week OR d.day >= CAST(:last_monthStart AS date)
    GROUP BY 1, 2
),
-- How often each weekday occurs in a period's days: a weekday that occurs five times must not win by that alone
occurrences AS (
    SELECT 'month' AS period, EXTRACT(ISODOW FROM g.day)::int AS weekday, COUNT(*) AS days
    FROM generate_series(CAST(:monthEnd AS date) - 28, CAST(:monthEnd AS date) - 1, interval '1 day') AS g(day)
    GROUP BY 2
    UNION ALL
    SELECT 'last_month', EXTRACT(ISODOW FROM g.day)::int, COUNT(*)
    FROM generate_series(CAST(:last_monthStart AS date), CAST(:last_monthEnd AS date) - 1, interval '1 day') AS g(day)
    GROUP BY 2
),
busiest AS (
    SELECT DISTINCT ON (c.scope, c.period) c.scope, c.period, c.day, c.weekday, c.value
    FROM (
        SELECT d.scope, 'week' AS period, d.day, NULL::int AS weekday, d.week_puzzles::numeric AS value, d.week_puzzles AS puzzles
        FROM by_day d
        WHERE d.week_puzzles > 0
        UNION ALL
        SELECT w.scope, w.period, NULL::date, w.weekday, ROUND(w.puzzles::numeric / o.days, 2), w.puzzles
        FROM (
            SELECT d.scope, 'month' AS period, EXTRACT(ISODOW FROM d.day)::int AS weekday, SUM(d.month_puzzles) AS puzzles
            FROM by_day d
            GROUP BY 1, 3
            UNION ALL
            SELECT d.scope, 'last_month', EXTRACT(ISODOW FROM d.day)::int, SUM(d.last_month_puzzles)
            FROM by_day d
            GROUP BY 1, 3
        ) w
        JOIN occurrences o ON o.period = w.period AND o.weekday = w.weekday
        WHERE w.puzzles > 0
    ) c
    ORDER BY c.scope, c.period, c.value DESC, c.puzzles DESC, c.day DESC NULLS LAST, c.weekday
),
-- People: who was active in the period (a finished result, as community_player_stats counts it) and who registered
people AS (
    SELECT
        CASE WHEN GROUPING(LOWER(p.country)) = 1 THEN 'world' ELSE LOWER(p.country) END AS scope,
        COUNT(*) FILTER (WHERE s.solves7d > 0) AS week_puzzlers,
        COUNT(*) FILTER (WHERE s.solves30d > 0) AS month_puzzlers,
        COUNT(*) FILTER (WHERE s.solves_last_month > 0) AS last_month_puzzlers,
        COUNT(*) FILTER (WHERE s.solved_total > 0) AS all_time_puzzlers,
        COUNT(DISTINCT LOWER(p.country)) FILTER (WHERE s.solves7d > 0 AND {$validCountry}) AS week_countries,
        COUNT(DISTINCT LOWER(p.country)) FILTER (WHERE s.solves30d > 0 AND {$validCountry}) AS month_countries,
        COUNT(DISTINCT LOWER(p.country)) FILTER (WHERE s.solves_last_month > 0 AND {$validCountry}) AS last_month_countries,
        COUNT(DISTINCT LOWER(p.country)) FILTER (WHERE s.solved_total > 0 AND {$validCountry}) AS all_time_countries,
        -- Accounts, not names typed in for a pair: a player with a user account
        COUNT(*) FILTER (WHERE p.user_id IS NOT NULL AND p.registered_at >= :weekStart) AS week_new,
        COUNT(*) FILTER (WHERE p.user_id IS NOT NULL AND p.registered_at >= :monthStart) AS month_new,
        COUNT(*) FILTER (WHERE p.user_id IS NOT NULL AND p.registered_at >= :last_monthStart AND p.registered_at < :last_monthEnd) AS last_month_new,
        COUNT(*) FILTER (WHERE p.user_id IS NOT NULL) AS all_time_new,
        -- A registration is known the moment it happens: the previous window's count is the one shown back then
        COUNT(*) FILTER (WHERE p.user_id IS NOT NULL AND p.registered_at >= :weekPrevStart AND p.registered_at < :weekStart) AS week_prev_new,
        COUNT(*) FILTER (WHERE p.user_id IS NOT NULL AND p.registered_at >= :monthPrevStart AND p.registered_at < :monthStart) AS month_prev_new,
        COUNT(*) FILTER (WHERE p.user_id IS NOT NULL AND p.registered_at >= :last_monthPrevStart AND p.registered_at < :last_monthStart) AS last_month_prev_new
    FROM player p
    LEFT JOIN community_player_stats s ON s.player_id = p.id
    GROUP BY GROUPING SETS ((LOWER(p.country)), ())
),
-- Who was active in the previous windows (the deltas and their privacy floor): a result's tracker and its registered
-- members, as community_player_stats counts the current windows - only the results of the last 60 days / 2 months,
-- and only those logged by then (PrevAsOf)
previous_people AS (
    SELECT
        CASE WHEN GROUPING(LOWER(p.country)) = 1 THEN 'world' ELSE LOWER(p.country) END AS scope,
        COUNT(DISTINCT x.player_id) FILTER (WHERE {$inPrevWeekX}) AS week_puzzlers,
        COUNT(DISTINCT x.player_id) FILTER (WHERE {$inPrevMonthX}) AS month_puzzlers,
        COUNT(DISTINCT x.player_id) FILTER (WHERE {$inPrevLastMonthX}) AS last_month_puzzlers,
        COUNT(DISTINCT LOWER(p.country)) FILTER (WHERE {$inPrevWeekX} AND {$validCountry}) AS week_countries,
        COUNT(DISTINCT LOWER(p.country)) FILTER (WHERE {$inPrevMonthX} AND {$validCountry}) AS month_countries,
        COUNT(DISTINCT LOWER(p.country)) FILTER (WHERE {$inPrevLastMonthX} AND {$validCountry}) AS last_month_countries
    FROM (
        SELECT r.tracker_id AS player_id, r.day_at, r.month_at, r.tracked_at
        FROM results r
        WHERE r.is_solve AND r.tracker_id IS NOT NULL
            AND (r.day_at >= :monthPrevStart OR r.month_at >= :last_monthPrevStart)
        UNION ALL
        SELECT (elem ->> 'player_id')::uuid, r.day_at, r.month_at, r.tracked_at
        FROM results r
        JOIN puzzle_solving_time t ON t.id = r.time_id
        CROSS JOIN LATERAL json_array_elements(t.team -> 'puzzlers') AS elem
        WHERE r.is_solve AND r.has_team
            AND elem ->> 'player_id' IS NOT NULL AND elem ->> 'player_id' <> ''
            AND (r.day_at >= :monthPrevStart OR r.month_at >= :last_monthPrevStart)
    ) x
    JOIN player p ON p.id = x.player_id
    GROUP BY GROUPING SETS ((LOWER(p.country)), ())
),
people_per_period AS (
    SELECT pe.scope, v.period, v.puzzlers, v.countries, v.new_puzzlers, v.prev_puzzlers, v.prev_countries, v.prev_new_puzzlers
    FROM people pe
    LEFT JOIN previous_people pr ON pr.scope = pe.scope
    CROSS JOIN LATERAL (
        VALUES
            ('week', pe.week_puzzlers, pe.week_countries, pe.week_new, COALESCE(pr.week_puzzlers, 0), COALESCE(pr.week_countries, 0), pe.week_prev_new),
            ('month', pe.month_puzzlers, pe.month_countries, pe.month_new, COALESCE(pr.month_puzzlers, 0), COALESCE(pr.month_countries, 0), pe.month_prev_new),
            ('last_month', pe.last_month_puzzlers, pe.last_month_countries, pe.last_month_new, COALESCE(pr.last_month_puzzlers, 0), COALESCE(pr.last_month_countries, 0), pe.last_month_prev_new),
            ('all_time', pe.all_time_puzzlers, pe.all_time_countries, pe.all_time_new, NULL, NULL, NULL)
    ) v(period, puzzlers, countries, new_puzzlers, prev_puzzlers, prev_countries, prev_new_puzzlers)
)
SELECT
    sc.scope,
    w.period,
    CASE WHEN w.period = 'all_time' THEN fs.first_solved_at ELSE w.start_at END,
    w.end_at,
    COALESCE(t.puzzles, 0),
    COALESCE(t.pieces, 0),
    COALESCE(t.seconds, 0),
    COALESCE(pe.puzzlers, 0),
    CASE WHEN sc.scope = 'world' THEN COALESCE(pe.countries, 0) END,
    COALESCE(pe.new_puzzlers, 0),
    b.day,
    b.weekday,
    b.value,
    f.pieces_count,
    f.puzzles,
    r.country_rank,
    :now::timestamp,
    -- The previous window: none for All time; the countries for the world only
    CASE WHEN w.period <> 'all_time' THEN COALESCE(t.prev_puzzles, 0) END,
    CASE WHEN w.period <> 'all_time' THEN COALESCE(t.prev_pieces, 0) END,
    CASE WHEN w.period <> 'all_time' THEN COALESCE(t.prev_seconds, 0) END,
    CASE WHEN w.period <> 'all_time' THEN COALESCE(pe.prev_puzzlers, 0) END,
    CASE WHEN w.period <> 'all_time' AND sc.scope = 'world' THEN COALESCE(pe.prev_countries, 0) END,
    CASE WHEN w.period <> 'all_time' THEN COALESCE(pe.prev_new_puzzlers, 0) END
FROM scopes sc
CROSS JOIN windows w
LEFT JOIN totals t ON t.scope = sc.scope AND t.period = w.period
LEFT JOIN first_solved fs ON fs.scope = sc.scope
LEFT JOIN people_per_period pe ON pe.scope = sc.scope AND pe.period = w.period
LEFT JOIN busiest b ON b.scope = sc.scope AND b.period = w.period
LEFT JOIN favourite f ON f.scope = sc.scope AND f.period = w.period
LEFT JOIN ranks r ON r.scope = sc.scope AND r.period = w.period
ON CONFLICT (scope, period) DO UPDATE SET
    period_start = EXCLUDED.period_start,
    period_end = EXCLUDED.period_end,
    puzzles = EXCLUDED.puzzles,
    pieces = EXCLUDED.pieces,
    seconds = EXCLUDED.seconds,
    puzzlers = EXCLUDED.puzzlers,
    countries = EXCLUDED.countries,
    new_puzzlers = EXCLUDED.new_puzzlers,
    busiest_day = EXCLUDED.busiest_day,
    busiest_weekday = EXCLUDED.busiest_weekday,
    busiest_puzzles = EXCLUDED.busiest_puzzles,
    favourite_pieces = EXCLUDED.favourite_pieces,
    favourite_pieces_puzzles = EXCLUDED.favourite_pieces_puzzles,
    country_rank = EXCLUDED.country_rank,
    computed_at = EXCLUDED.computed_at,
    prev_puzzles = EXCLUDED.prev_puzzles,
    prev_pieces = EXCLUDED.prev_pieces,
    prev_seconds = EXCLUDED.prev_seconds,
    prev_puzzlers = EXCLUDED.prev_puzzlers,
    prev_countries = EXCLUDED.prev_countries,
    prev_new_puzzlers = EXCLUDED.prev_new_puzzlers
SQL;

        $written = (int) $this->database->executeStatement($sql, $parameters);

        // A country nobody lives in any more must not keep stale rows
        $this->database->executeStatement(
            'DELETE FROM community_period_stats WHERE computed_at < :now',
            ['now' => self::format($now)],
        );

        return $written;
    }

    private static function format(DateTimeImmutable $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }
}
