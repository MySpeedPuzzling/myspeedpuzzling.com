<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\RecapGoodNewsFacts;

/**
 * What was true about a solo solve when it was added - for the recap's good-news line (RecapGoodNewsPicker,
 * docs/features/insights/prediction-feel.md). Only for the player themselves and an admin: it reads the player's own
 * history. Two statements, both by index: the player's own results, the other results of the puzzle.
 *
 * - Own times: solo, timed, not suspicious, solved before this one - (solved, tracked), the order
 *   GetPredictionBasis and the predictions use.
 * - "Usual" = the median of at least MINIMUM_FOR_USUAL boxed ones at the same piece count in 12 months.
 * - The last and the first time are nothing when that solve was unboxed: the predictions know no unboxed time, so "Why?"
 *   on the same card names another one. An unboxed solve is compared with an unboxed last one, and the line says so.
 * - A result known to its month or year stands on the first day of it, the order the predictions use; a result known to
 *   its year only is counted in no month.
 * - Counts of results: as the tracker or a registered member of the pair/team (CountsAsSolve), not suspicious.
 * - Other players: only two counts and no names. First tries of players who opted out of rankings are left out, and a
 *   player who opted out themselves is not compared with anybody.
 */
readonly final class GetRecapGoodNewsFacts
{
    public const int MINIMUM_FOR_USUAL = 5;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function ofTime(string $timeId): null|RecapGoodNewsFacts
    {
        $own = $this->ownHistory($timeId);

        if ($own === null) {
            return null;
        }

        $others = $this->others($timeId);
        $solvedAt = new DateTimeImmutable($own['solved_at']);
        $usual = (int) $own['usual_count'] >= self::MINIMUM_FOR_USUAL ? $own['usual'] : null;
        $usualYearEarlier = (int) $own['usual_year_earlier_count'] >= self::MINIMUM_FOR_USUAL ? $own['usual_year_earlier'] : null;
        $optedOut = (bool) $own['ranking_opted_out'];

        return new RecapGoodNewsFacts(
            suspicious: (bool) $own['suspicious'],
            firstTry: (bool) $own['first_attempt'],
            previousBest: self::seconds($own['previous_best']),
            previousLast: self::seconds($own['previous_last']),
            previousFirst: self::seconds($own['previous_first']),
            previousBestAtSize: self::seconds($own['best_at_size']),
            resultsAtSize: (int) $own['results_at_size'],
            usualAtSize: self::seconds($usual),
            usualAtSizeYearEarlier: self::seconds($usualYearEarlier),
            previousLastUnboxed: (bool) $own['previous_last_unboxed'],
            othersFirstTries: $optedOut ? 0 : $others['first_tries'],
            othersSlower: $optedOut ? 0 : $others['slower'],
            finishersBefore: $others['finishers'],
            nthResult: (int) $own['nth_result'],
            // "This month" only while it is: the recap can be opened much later
            nthThisMonth: $solvedAt->format('Y-m') === $this->clock->now()->format('Y-m') ? (int) $own['nth_this_month'] : 0,
        );
    }

    /**
     * @return null|array{suspicious: bool, first_attempt: bool, solved_at: string, ranking_opted_out: bool, previous_best: null|int|string, previous_last: null|int|string, previous_last_unboxed: null|bool, previous_first: null|int|string, best_at_size: null|int|string, results_at_size: int|string, usual: null|float|string, usual_count: int|string, usual_year_earlier: null|float|string, usual_year_earlier_count: int|string, nth_result: int|string, nth_this_month: int|string}
     */
    private function ownHistory(string $timeId): null|array
    {
        $counts = CountsAsSolve::condition('pst');

        /** @var false|array{suspicious: bool, first_attempt: bool, solved_at: string, ranking_opted_out: bool, previous_best: null|int|string, previous_last: null|int|string, previous_last_unboxed: null|bool, previous_first: null|int|string, best_at_size: null|int|string, results_at_size: int|string, usual: null|float|string, usual_count: int|string, usual_year_earlier: null|float|string, usual_year_earlier_count: int|string, nth_result: int|string, nth_this_month: int|string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
            WITH me AS MATERIALIZED (
                SELECT
                    t.id, t.player_id, t.puzzle_id, t.suspicious, t.first_attempt, t.unboxed, t.tracked_at,
                    COALESCE(t.finished_at, t.tracked_at) AS solved_at,
                    COALESCE(t.pieces_count_snapshot, z.pieces_count) AS pieces_count,
                    tracker.ranking_opted_out
                FROM puzzle_solving_time t
                JOIN puzzle z ON z.id = t.puzzle_id
                JOIN player tracker ON tracker.id = t.player_id
                WHERE t.id = :timeId AND t.puzzling_type = 'solo'
            ),
            mine AS (
                SELECT pst.id FROM puzzle_solving_time pst WHERE pst.player_id = (SELECT player_id FROM me)
                UNION
                SELECT pst.id FROM puzzle_solving_time pst
                WHERE pst.team IS NOT NULL
                    AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', (SELECT player_id::text FROM me)))
            ),
            before AS (
                SELECT
                    pst.puzzle_id,
                    pst.seconds_to_solve AS seconds,
                    pst.tracked_at,
                    COALESCE(pst.finished_at, pst.tracked_at) AS solved_at,
                    -- Known to its year only: stands on 1 January, yet it is no result of that month
                    (pst.finished_at_precision IS DISTINCT FROM 'year') AS has_month,
                    COALESCE(pst.pieces_count_snapshot, z.pieces_count) AS pieces_count,
                    -- The times this solve can be compared with - a personal best beats the unboxed ones too
                    (pst.puzzling_type = 'solo' AND pst.seconds_to_solve IS NOT NULL) AS comparable,
                    pst.unboxed
                FROM mine
                JOIN puzzle_solving_time pst ON pst.id = mine.id
                JOIN puzzle z ON z.id = pst.puzzle_id
                CROSS JOIN me
                WHERE pst.id <> me.id
                    AND pst.suspicious = false
                    AND {$counts}
                    AND (COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at) < (me.solved_at, me.tracked_at)
            )
            SELECT
                me.suspicious,
                me.first_attempt,
                me.solved_at,
                me.ranking_opted_out,
                MIN(b.seconds) FILTER (WHERE b.comparable AND b.puzzle_id = me.puzzle_id) AS previous_best,
                (ARRAY_AGG(CASE WHEN b.unboxed AND NOT me.unboxed THEN NULL ELSE b.seconds END ORDER BY b.solved_at DESC, b.tracked_at DESC) FILTER (WHERE b.comparable AND b.puzzle_id = me.puzzle_id))[1] AS previous_last,
                (ARRAY_AGG(b.unboxed ORDER BY b.solved_at DESC, b.tracked_at DESC) FILTER (WHERE b.comparable AND b.puzzle_id = me.puzzle_id))[1] AS previous_last_unboxed,
                (ARRAY_AGG(CASE WHEN b.unboxed THEN NULL ELSE b.seconds END ORDER BY b.solved_at, b.tracked_at) FILTER (WHERE b.comparable AND b.puzzle_id = me.puzzle_id))[1] AS previous_first,
                MIN(b.seconds) FILTER (WHERE b.comparable AND b.pieces_count = me.pieces_count) AS best_at_size,
                COUNT(*) FILTER (WHERE b.comparable AND b.pieces_count = me.pieces_count) AS results_at_size,
                PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY b.seconds) FILTER (WHERE b.comparable AND b.unboxed = false AND b.pieces_count = me.pieces_count AND b.solved_at >= me.solved_at - INTERVAL '1 year') AS usual,
                COUNT(*) FILTER (WHERE b.comparable AND b.unboxed = false AND b.pieces_count = me.pieces_count AND b.solved_at >= me.solved_at - INTERVAL '1 year') AS usual_count,
                PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY b.seconds) FILTER (WHERE b.comparable AND b.unboxed = false AND b.pieces_count = me.pieces_count AND b.solved_at < me.solved_at - INTERVAL '1 year' AND b.solved_at >= me.solved_at - INTERVAL '2 years') AS usual_year_earlier,
                COUNT(*) FILTER (WHERE b.comparable AND b.unboxed = false AND b.pieces_count = me.pieces_count AND b.solved_at < me.solved_at - INTERVAL '1 year' AND b.solved_at >= me.solved_at - INTERVAL '2 years') AS usual_year_earlier_count,
                COUNT(b.puzzle_id) + 1 AS nth_result,
                COUNT(b.puzzle_id) FILTER (WHERE b.has_month AND DATE_TRUNC('month', b.solved_at) = DATE_TRUNC('month', me.solved_at)) + 1 AS nth_this_month
            FROM me
            LEFT JOIN before b ON true
            GROUP BY me.suspicious, me.first_attempt, me.solved_at, me.ranking_opted_out
            SQL,
            ['timeId' => $timeId],
        );

        return $row === false ? null : $row;
    }

    /**
     * @return array{first_tries: int, slower: int, finishers: int}
     */
    private function others(string $timeId): array
    {
        $counts = CountsAsSolve::condition('pst');

        /** @var false|array{first_tries: int|string, slower: int|string, finishers: int|string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
            WITH others AS (
                SELECT
                    COALESCE(pst.puzzling_team_id::text, pst.player_id::text, pst.id::text) AS solver,
                    pst.seconds_to_solve AS seconds,
                    me.seconds_to_solve AS my_seconds,
                    (
                        pst.puzzling_type = 'solo' AND pst.first_attempt AND pst.unboxed = false
                        AND pst.seconds_to_solve IS NOT NULL AND other.ranking_opted_out = false
                    ) AS is_ranked_first_try
                FROM puzzle_solving_time me
                JOIN puzzle_solving_time pst ON pst.puzzle_id = me.puzzle_id
                -- A result without a tracker (imported from an event) is a finish, never a compared first try
                LEFT JOIN player other ON other.id = pst.player_id
                WHERE me.id = :timeId
                    AND pst.id <> me.id
                    AND pst.player_id IS DISTINCT FROM me.player_id
                    AND pst.tracked_at <= me.tracked_at
                    AND pst.suspicious = false
                    AND {$counts}
            )
            SELECT
                COUNT(*) FILTER (WHERE is_ranked_first_try) AS first_tries,
                COUNT(*) FILTER (WHERE is_ranked_first_try AND seconds > my_seconds) AS slower,
                COUNT(DISTINCT solver) AS finishers
            FROM others
            SQL,
            ['timeId' => $timeId],
        );

        return [
            'first_tries' => $row !== false ? (int) $row['first_tries'] : 0,
            'slower' => $row !== false ? (int) $row['slower'] : 0,
            'finishers' => $row !== false ? (int) $row['finishers'] : 0,
        ];
    }

    private static function seconds(null|int|float|string $value): null|int
    {
        return $value !== null ? (int) round((float) $value) : null;
    }
}
