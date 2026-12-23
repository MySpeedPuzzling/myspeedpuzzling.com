<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\CountsAsSolve;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\FeedWeight;
use SpeedPuzzling\Web\Value\PlayerMomentType;

/**
 * What a finish meant at the moment it was logged (docs/features/home-feed/phase-2-feed.md "Facts"), worked out "as of"
 * the result's `tracked_at`: a later faster time never rewrites "3rd of 214". The live writer, the edit refresh and the
 * backfill all go through here, so their facts can never disagree. Two statements per result, both by index.
 *
 * - Rank: the time's place among the puzzle's best times of the same kind (solo / pair / team; a pair or team is one
 *   solver - the leaderboard's like with like), timed and finished results only, times needing verification left out.
 *   The pool is the puzzle page's as a guest sees it (PuzzlesSorter::filterOutPrivateProfiles()), so the card and the
 *   page agree: other private players are left out by their own setting - a pair or team only when every member is
 *   private - and players opted out of rankings count, as they do there. The facts are one row for every reader, so a
 *   viewer's allow list or blocks never change them. No rank for an opted-out actor nor for a relax solve.
 * - Personal best on the piece count: the same definition as PlayerMomentDetector::personalBests() - solo timed times
 *   of the same piece count, ordered by when solved, then tracked, then id.
 * - Running totals (n-th result, pieces placed, n-th of a brand, first of a piece count) count the actor's results as
 *   tracker or registered member (CountsAsSolve), in the same order.
 */
readonly final class FeedFactsCalculator
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array{facts: FeedFacts, weight: int}
     */
    public function calculate(string $solvingTimeId, string $actorId): array
    {
        $solve = CountsAsSolve::condition('r');
        $pieces = CountsAsSolve::piecesPuzzled('r', 'r.pieces_count');
        $trackerIsPublic = PrivateProfileAccess::sqlPublicByOwnSetting('op');
        $memberIsPublic = PrivateProfileAccess::sqlPublicByOwnSetting('om');

        $sql = <<<SQL
WITH me AS (
    SELECT
        t.id,
        t.puzzle_id,
        t.puzzling_type,
        t.seconds_to_solve,
        t.tracked_at,
        t.first_attempt,
        t.unboxed,
        t.competition_id,
        LEAST(COALESCE(t.finished_at, t.tracked_at), t.tracked_at) AS solved_at,
        COALESCE(t.puzzling_team_id::text, t.player_id::text, t.id::text) AS solver,
        z.pieces_count,
        z.manufacturer_id,
        COALESCE(actor.ranking_opted_out, false) AS actor_opted_out
    FROM puzzle_solving_time t
    JOIN puzzle z ON z.id = t.puzzle_id
    LEFT JOIN player actor ON actor.id = :actorId
    WHERE t.id = :timeId
),
others AS (
    SELECT
        COALESCE(o.puzzling_team_id::text, o.player_id::text, o.id::text) AS solver,
        MIN(o.seconds_to_solve) AS best
    FROM puzzle_solving_time o
    JOIN me ON o.puzzle_id = me.puzzle_id AND o.puzzling_type = me.puzzling_type
    LEFT JOIN player op ON op.id = o.player_id
    WHERE o.seconds_to_solve IS NOT NULL
        AND o.suspicious = false
        AND o.pieces_placed IS NULL
        AND o.relay_result_id IS NULL
        AND o.tracked_at <= me.tracked_at
        AND o.id <> me.id
        AND (
            -- Nobody's yet (an imported single person) or a public player's
            (o.team IS NULL AND (op.id IS NULL OR {$trackerIsPublic}))
            -- A guest without a profile is not private
            OR (o.team IS NOT NULL AND EXISTS (
                SELECT 1
                FROM json_array_elements(o.team -> 'puzzlers') AS member(puzzler)
                LEFT JOIN player om ON om.id = (member.puzzler ->> 'player_id')::uuid
                WHERE om.id IS NULL OR {$memberIsPublic}
            ))
        )
    GROUP BY 1
)
SELECT
    me.seconds_to_solve,
    me.puzzling_type,
    me.first_attempt,
    me.unboxed,
    me.pieces_count,
    me.competition_id IS NOT NULL AS at_event,
    me.actor_opted_out,
    (SELECT COUNT(*) FROM others WHERE others.solver <> me.solver AND others.best < me.seconds_to_solve) + 1 AS rank,
    (SELECT COUNT(*) FROM others WHERE others.solver <> me.solver) + 1 AS solvers,
    -- A tie is no record: somebody else at or under this time
    (SELECT COUNT(*) FROM others WHERE others.solver <> me.solver AND others.best <= me.seconds_to_solve) AS at_or_under,
    -- The best time before this one, the solver's own earlier ones included: the record it beat
    (SELECT MIN(others.best) FROM others) AS record_before,
    -- The actor's own earlier solo time on this puzzle (opted out or not - it is their own)
    (
        SELECT MIN(p.seconds_to_solve)
        FROM puzzle_solving_time p
        WHERE p.puzzle_id = me.puzzle_id
            AND p.player_id = :actorId
            AND p.puzzling_type = 'solo'
            AND p.seconds_to_solve IS NOT NULL
            AND p.suspicious = false
            AND p.pieces_placed IS NULL
            AND p.tracked_at < me.tracked_at
            AND p.id <> me.id
    ) AS own_previous_best,
    -- Personal best on the piece count: PlayerMomentDetector::personalBests()'s order (solved, tracked, id)
    (
        SELECT MIN(p.seconds_to_solve)
        FROM puzzle_solving_time p
        JOIN puzzle pz ON pz.id = p.puzzle_id
        WHERE p.player_id = :actorId
            AND p.puzzling_type = 'solo'
            AND p.seconds_to_solve IS NOT NULL
            AND p.suspicious = false
            AND pz.pieces_count = me.pieces_count
            AND p.id <> me.id
            AND (LEAST(COALESCE(p.finished_at, p.tracked_at), p.tracked_at), p.tracked_at, p.id) < (me.solved_at, me.tracked_at, me.id)
    ) AS pieces_previous_best
FROM me
SQL;

        /** @var false|array{seconds_to_solve: null|int|string, puzzling_type: string, first_attempt: bool, unboxed: bool, pieces_count: int|string, at_event: bool, actor_opted_out: bool, rank: int|string, solvers: int|string, at_or_under: int|string, record_before: null|int|string, own_previous_best: null|int|string, pieces_previous_best: null|int|string} $row */
        $row = $this->database->executeQuery($sql, ['timeId' => $solvingTimeId, 'actorId' => $actorId])->fetchAssociative();

        if ($row === false) {
            return ['facts' => new FeedFacts(), 'weight' => FeedWeight::PLAIN];
        }

        $countsSql = <<<SQL
WITH me AS (
    SELECT t.id, t.tracked_at, LEAST(COALESCE(t.finished_at, t.tracked_at), t.tracked_at) AS solved_at, z.pieces_count, z.manufacturer_id
    FROM puzzle_solving_time t
    JOIN puzzle z ON z.id = t.puzzle_id
    WHERE t.id = :timeId
),
mine AS (
    SELECT t.id FROM puzzle_solving_time t WHERE t.player_id = :actorId AND t.suspicious = false
    UNION
    SELECT t.id FROM puzzle_solving_time t
    WHERE t.team IS NOT NULL
        AND (t.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:actorId AS TEXT)))
        AND t.suspicious = false
),
upto AS (
    SELECT r.id, r.pieces_placed, z.pieces_count, z.manufacturer_id, r.id = me.id AS is_me
    FROM mine
    JOIN puzzle_solving_time r ON r.id = mine.id
    JOIN puzzle z ON z.id = r.puzzle_id
    CROSS JOIN me
    WHERE (LEAST(COALESCE(r.finished_at, r.tracked_at), r.tracked_at), r.tracked_at, r.id) <= (me.solved_at, me.tracked_at, me.id)
)
SELECT
    COUNT(*) FILTER (WHERE {$solve}) AS nth_result,
    COALESCE(SUM({$pieces}), 0) AS pieces_running,
    COALESCE(SUM({$pieces}) FILTER (WHERE r.is_me), 0) AS pieces_now,
    COUNT(*) FILTER (WHERE {$solve} AND r.manufacturer_id IS NOT DISTINCT FROM (SELECT manufacturer_id FROM me)) AS nth_of_brand,
    COUNT(*) FILTER (WHERE {$solve} AND r.pieces_count = (SELECT pieces_count FROM me)) AS nth_of_pieces
FROM upto r
SQL;

        /** @var false|array{nth_result: int|string, pieces_running: int|string, pieces_now: int|string, nth_of_brand: int|string, nth_of_pieces: int|string} $counts */
        $counts = $this->database->executeQuery($countsSql, ['timeId' => $solvingTimeId, 'actorId' => $actorId])->fetchAssociative();

        $seconds = $row['seconds_to_solve'] !== null ? (int) $row['seconds_to_solve'] : null;
        $relax = $seconds === null;
        $solo = $row['puzzling_type'] === 'solo';
        $piecesCount = (int) $row['pieces_count'];

        $rank = null;
        $of = null;

        // Relax solves and players opted out of rankings get no place (D-relax, the leaderboard's rule)
        if ($relax === false && $row['actor_opted_out'] === false) {
            $rank = (int) $row['rank'];
            $of = (int) $row['solvers'];
        }

        $ownPrevious = $row['own_previous_best'] !== null ? (int) $row['own_previous_best'] : null;
        $piecesPrevious = $row['pieces_previous_best'] !== null ? (int) $row['pieces_previous_best'] : null;

        // The record this time had to beat. A private player's own earlier time is not in the pool, but still their own
        $recordBefore = $row['record_before'] !== null ? (int) $row['record_before'] : null;

        if ($solo && $ownPrevious !== null) {
            $recordBefore = min($recordBefore ?? $ownPrevious, $ownPrevious);
        }

        // Strictly faster than everybody before, the solver's own earlier time too: equalling the record gives rank 1 but
        // no record, and neither does the record holder solving it again slower
        $puzzleRecord = $rank === 1
            && $of >= FeedWeight::MIN_SOLVERS_RECORD
            && (int) $row['at_or_under'] === 0
            && ($recordBefore === null || $seconds < $recordBefore);

        $nthResult = null;
        $piecesMilestone = null;
        $nthOfBrand = null;
        $firstOfPieces = null;
        $firstResult = false;

        if ($counts !== false) {
            $nth = (int) $counts['nth_result'];
            $running = (int) $counts['pieces_running'];
            $now = (int) $counts['pieces_now'];

            if (in_array($nth, PlayerMomentType::PUZZLE_MILESTONES, true)) {
                $nthResult = $nth;
            }

            // A new puzzler: the first result they ever logged (Home's "New puzzler" card, docs/features/home-feed/ranking.md)
            $firstResult = $nth === 1;

            foreach (PlayerMomentType::PIECES_MILESTONES as $milestone) {
                if ($running >= $milestone && $running - $now < $milestone) {
                    $piecesMilestone = $milestone;
                }
            }

            $brand = (int) $counts['nth_of_brand'];

            if (in_array($brand, FeedFacts::BRAND_MILESTONES, true)) {
                $nthOfBrand = $brand;
            }

            // A step up for somebody with a history: their first ever finish of a big piece count. A newcomer's first
            // puzzles are each "the first" of something, so it needs 10 earlier results
            if ($piecesCount >= FeedWeight::FIRST_OF_PIECES_FROM && (int) $counts['nth_of_pieces'] === 1 && $nth > 10) {
                $firstOfPieces = $piecesCount;
            }
        }

        $facts = new FeedFacts(
            rank: $rank,
            of: $of,
            puzzleRecord: $puzzleRecord,
            recordPrevious: $puzzleRecord ? $recordBefore : null,
            pbPrevious: $solo && $seconds !== null && $piecesPrevious !== null && $seconds < $piecesPrevious ? $piecesPrevious : null,
            ownBestPrevious: $solo && $seconds !== null && $ownPrevious !== null && $seconds < $ownPrevious ? $ownPrevious : null,
            prevBestSeconds: $solo ? $ownPrevious : null,
            firstTry: $row['first_attempt'],
            unboxed: $row['unboxed'],
            relax: $relax,
            nthResult: $nthResult,
            piecesMilestone: $piecesMilestone,
            nthOfBrand: $nthOfBrand,
            firstOfPieces: $firstOfPieces,
            firstResult: $firstResult,
        );

        return ['facts' => $facts, 'weight' => FeedWeight::of($facts, $seconds, $row['at_event'])];
    }
}
