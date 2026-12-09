<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\PuzzledPersonality;
use SpeedPuzzling\Web\Value\SolvingTimeSource;

/**
 * The one SQL source of "Puzzled" (docs/features/puzzled-2026.md): a person's results of a year, and the habits the
 * personalities are read from. GetYearRecapFacts (one player) and GetYearRecapCommunityFacts (everybody) build from it,
 * so a player's stored habit and the community distribution it is ranked in are computed by the same expression.
 *
 * A person-result is one result of one person: the tracker's own row, plus a row for every registered member of a
 * pair or team other than the tracker (the tracker is a member of the snapshot too) - a team time counts for each of
 * its people, never once per person more. Canonical filters (.claude/rules/queries.md): never a suspicious time, never
 * a secret puzzle (`hide_until` in the future), the year = COALESCE(finished_at, tracked_at) in [Jan 1, Jan 1 of the
 * next year). An imported event result (`imported`, SolvingTimeSource::EventImport) is a solve but never a time of
 * the player's: no seconds, no clock habit. Unfinished results are kept - their pieces were puzzled (CountsAsSolve) - and carry `is_solve = false`.
 * An imported result nobody has claimed has no tracker and no registered member: nobody's person-result, but a result
 * of the community totals (GetYearRecapCommunityFacts reads those from the results themselves).
 *
 * Parameters: `:yearStart`, `:yearEnd` (timestamps), `:now` (the app clock, for secret puzzles), and `:playerId` for
 * the one-player form.
 */
final class YearRecapPersonResults
{
    /**
     * Habit values are rounded to this many decimals in SQL, so the value stored in a player's payload and the values of
     * the community distribution are the same decimal - equal after the JSON round trip.
     */
    public const int HABIT_SCALE = 6;

    /**
     * The person-results of one player: their own rows, then the pair/team rows they are a registered member of and did
     * not track - two index paths (player_id, custom_pst_team_puzzlers_gin with its exact expression).
     */
    public static function sqlOfPlayer(): string
    {
        $columns = self::columns('pst.player_id');
        $memberColumns = self::columns('CAST(:playerId AS UUID)');
        $filters = self::filters();

        return <<<SQL
SELECT {$columns}
FROM puzzle_solving_time pst
INNER JOIN puzzle p ON p.id = pst.puzzle_id
WHERE pst.player_id = :playerId
    AND {$filters}
UNION ALL
SELECT {$memberColumns}
FROM puzzle_solving_time pst
INNER JOIN puzzle p ON p.id = pst.puzzle_id
WHERE pst.team IS NOT NULL
    AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
    AND pst.player_id IS DISTINCT FROM CAST(:playerId AS UUID)
    AND {$filters}
SQL;
    }

    /**
     * The person-results of everybody: each tracked row for its tracker, each other registered member of a pair or team
     * once more. A row without a tracker (an imported result nobody claimed) is nobody's - only its claimed members.
     * A member is a player that exists: a team snapshot keeps the id of a deleted account, never a person of the
     * distributions.
     */
    public static function sqlOfEveryone(): string
    {
        $columns = self::columns('pst.player_id');
        $memberColumns = self::columns("CAST(member.value ->> 'player_id' AS UUID)");
        $filters = self::filters();

        return <<<SQL
SELECT {$columns}
FROM puzzle_solving_time pst
INNER JOIN puzzle p ON p.id = pst.puzzle_id
WHERE pst.player_id IS NOT NULL
    AND {$filters}
UNION ALL
SELECT {$memberColumns}
FROM puzzle_solving_time pst
INNER JOIN puzzle p ON p.id = pst.puzzle_id
CROSS JOIN LATERAL json_array_elements(pst.team -> 'puzzlers') AS member(value)
INNER JOIN player member_player ON member_player.id = CAST(member.value ->> 'player_id' AS UUID)
WHERE pst.team IS NOT NULL
    AND member.value ->> 'player_id' IS NOT NULL
    AND CAST(member.value ->> 'player_id' AS UUID) IS DISTINCT FROM pst.player_id
    AND {$filters}
SQL;
    }

    /**
     * The nine habit ratios of every person of `person_results` (a CTE of one of the forms above) with 5+
     * solves. Only solves count; one row per person: `person_id`, `solves` and one column per PuzzledPersonality value.
     *
     * - perfectionist: share of solves that were not a first try;
     * - weekender: share of Saturday/Sunday solves among the solves that know their day (0 when none does);
     * - explorer: distinct brands per √solves;
     * - event_regular: share at an event (an edition, a one-time event or a series pick);
     * - no_peeking: share unboxed;
     * - team_player: share in a pair or team;
     * - zen: share without a clock among the solves that are the player's own record - a relay team's result has no time
     *   of its own and is no relax solve (IsRelayResult); an imported event result is never a time of the player's
     *   (its clock is the organiser's sheet), so it is left out of the share (0 when only imported solves);
     * - steady: active months (a result known only to its year has no month);
     * - marathoner: share of 1000+ pieces.
     */
    public static function sqlHabits(int $minimumSolves): string
    {
        $scale = self::HABIT_SCALE;
        $hit = self::habitHits();
        $base = self::HABIT_BASES;

        return <<<SQL
SELECT
    r.person_id,
    COUNT(*) AS solves,
    ROUND(AVG({$hit['perfectionist']}), {$scale}) AS perfectionist,
    COALESCE(ROUND(AVG({$hit['weekender']}) FILTER (WHERE {$base['weekender']}), {$scale}), 0) AS weekender,
    ROUND(CAST({$hit['explorer']} AS NUMERIC) / SQRT(CAST(COUNT(*) AS NUMERIC)), {$scale}) AS explorer,
    ROUND(AVG({$hit['event_regular']}), {$scale}) AS event_regular,
    ROUND(AVG({$hit['no_peeking']}), {$scale}) AS no_peeking,
    ROUND(AVG({$hit['team_player']}), {$scale}) AS team_player,
    COALESCE(ROUND(AVG({$hit['zen']}) FILTER (WHERE {$base['zen']}), {$scale}), 0) AS zen,
    {$hit['steady']} AS steady,
    ROUND(AVG({$hit['marathoner']}), {$scale}) AS marathoner
FROM person_results r
WHERE r.is_solve
GROUP BY r.person_id
HAVING COUNT(*) >= {$minimumSolves}
SQL;
    }

    /**
     * The numbers behind the habits of one person of `person_results` with 5+ solves, as the player knows them (the
     * personality slide's "why": "12 of your 40 puzzles were at events"): per PuzzledPersonality value a `<value>_count`
     * and a `<value>_of` column, from the same expressions as sqlHabits() - so the reason always agrees with the ratio
     * it is ranked by. A share's count is the solves showing the habit and its `of` the solves it is a share of (the
     * solves that know their day for weekender, the non-imported ones for zen, else every solve); explorer counts the
     * distinct brands of every solve, steady the active months of the 12.
     */
    public static function sqlHabitCounts(int $minimumSolves): string
    {
        $hit = self::habitHits();
        $columns = [];

        foreach (self::habitColumns() as $habit) {
            $base = self::HABIT_BASES[$habit] ?? null;

            [$count, $of] = match ($habit) {
                'explorer' => [$hit['explorer'], 'COUNT(*)'],
                'steady' => [$hit['steady'], '12'],
                default => $base === null
                    ? ["SUM({$hit[$habit]})", 'COUNT(*)']
                    : ["COALESCE(SUM({$hit[$habit]}) FILTER (WHERE {$base}), 0)", "COUNT(*) FILTER (WHERE {$base})"],
            };

            $columns[] = "{$count} AS {$habit}_count";
            $columns[] = "{$of} AS {$habit}_of";
        }

        $columns = implode(",\n    ", $columns);

        return <<<SQL
SELECT
    r.person_id,
    {$columns}
FROM person_results r
WHERE r.is_solve
GROUP BY r.person_id
HAVING COUNT(*) >= {$minimumSolves}
SQL;
    }

    /**
     * The habits whose share is of only some solves: weekender of the solves that know their day, zen of the solves
     * that are a time of the player's (not imported)
     */
    private const array HABIT_BASES = [
        'weekender' => 'r.exact_day',
        'zen' => 'NOT r.imported',
    ];

    /**
     * One expression per habit, shared by sqlHabits() and sqlHabitCounts(): 1/0 per solve for a share, the aggregate
     * itself for explorer (distinct brands) and steady (active months)
     *
     * @return array<string, string>
     */
    private static function habitHits(): array
    {
        $notRelay = IsRelayResult::notRelay('r');

        return [
            'perfectionist' => 'CASE WHEN r.first_attempt THEN 0 ELSE 1 END',
            'weekender' => 'CASE WHEN EXTRACT(ISODOW FROM r.solved_on) >= 6 THEN 1 ELSE 0 END',
            'explorer' => 'COUNT(DISTINCT r.manufacturer_id)',
            'event_regular' => 'CASE WHEN r.competition_id IS NOT NULL OR r.competition_series_id IS NOT NULL THEN 1 ELSE 0 END',
            'no_peeking' => 'CASE WHEN r.unboxed THEN 1 ELSE 0 END',
            'team_player' => "CASE WHEN r.puzzling_type <> 'solo' THEN 1 ELSE 0 END",
            'zen' => "CASE WHEN r.seconds_to_solve IS NULL AND {$notRelay} THEN 1 ELSE 0 END",
            'steady' => "COUNT(DISTINCT DATE_TRUNC('month', r.solved_on)) FILTER (WHERE r.finished_at_precision IS DISTINCT FROM 'year')",
            'marathoner' => 'CASE WHEN r.pieces_count >= 1000 THEN 1 ELSE 0 END',
        ];
    }

    /**
     * @return list<string> the habit columns of sqlHabits(), in PuzzledPersonality's order
     */
    public static function habitColumns(): array
    {
        return array_map(static fn (PuzzledPersonality $personality): string => $personality->value, PuzzledPersonality::cases());
    }

    private static function columns(string $personId): string
    {
        $isSolve = CountsAsSolve::condition('pst');
        $piecesPuzzled = CountsAsSolve::piecesPuzzled('pst', 'p.pieces_count');
        $secondsPuzzled = CountsAsSolve::secondsPuzzled('pst');
        $exactDay = DatePrecision::sqlExactDay('pst');
        $imported = SolvingTimeSource::EventImport->value;

        return <<<SQL
{$personId} AS person_id,
    pst.id AS time_id,
    pst.puzzle_id,
    p.manufacturer_id,
    p.pieces_count,
    COALESCE(pst.finished_at, pst.tracked_at) AS solved_on,
    pst.tracked_at,
    pst.finished_at_precision,
    ({$exactDay}) AS exact_day,
    {$isSolve} AS is_solve,
    {$piecesPuzzled} AS pieces_puzzled,
    {$secondsPuzzled} AS seconds_puzzled,
    pst.seconds_to_solve,
    pst.first_attempt,
    pst.unboxed,
    pst.puzzling_type,
    pst.competition_id,
    pst.competition_series_id,
    pst.relay_result_id,
    pst.created_via,
    (pst.created_via IS NOT DISTINCT FROM '{$imported}') AS imported,
    pst.team
SQL;
    }

    private static function filters(): string
    {
        return <<<SQL
pst.suspicious = false
    AND COALESCE(pst.finished_at, pst.tracked_at) >= :yearStart
    AND COALESCE(pst.finished_at, pst.tracked_at) < :yearEnd
    AND (p.hide_until IS NULL OR p.hide_until <= :now)
SQL;
    }
}
