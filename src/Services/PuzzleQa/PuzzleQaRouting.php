<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleQa;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\CountsAsSolve;
use SpeedPuzzling\Web\Query\GetQuestionsForYou;
use SpeedPuzzling\Web\Query\IsRelayResult;
use SpeedPuzzling\Web\Value\CountryLanguage;
use SpeedPuzzling\Web\Value\SolvingTimeSource;

/**
 * Who is asked a question about a puzzle (docs/features/home-feed/phase-5-puzzle-qa.md "Routing: who is asked") - every
 * number here is a constant pinned by PuzzleQaRoutingTest. One ordered statement picks the candidates:
 *
 * Who can be asked (all of): a registered player who solved the puzzle (tracker or registered pair/team member of a
 * result that counts as a solve - not unfinished, not a relay leg, not waiting for verification); not the asker; Q&A on
 * for them (only admins while the flag is dark); "Questions for you" not switched off; no block either way with the
 * asker and the asker not in their feed mutes; active - took part in a newsworthy result (not a bulk backlog, a
 * spreadsheet or an event import) in the last ACTIVE_DAYS; under the caps (ASKS_PER_WEEK in 7 days, ASKS_PER_DAY in 24
 * hours, never twice for a question, never twice for the same puzzle within SAME_PUZZLE_DAYS); not tired (their last
 * FATIGUE_ASKS asks all went unanswered by them while they still needed help - not settled by somebody else's answer the
 * asker marked, not retired by RETIRED_AT answers, not deleted - skipped for FATIGUE_DAYS after the last of them).
 *
 * Who first: the question's language (their locale or their country's language), people the asker follows, the most
 * recent solve of this puzzle (by finished_at, nulls last), people who answered before (180 days), then random().
 */
readonly final class PuzzleQaRouting
{
    public const int WAVE_SIZE = 5;
    public const int MAX_ASKS_PER_QUESTION = 10;
    public const int WAVE_2_DELAY_HOURS = 24;
    public const int ACTIVE_DAYS = 60;
    public const int ASKS_PER_WEEK = 2;
    public const int ASKS_PER_DAY = 1;
    public const int SAME_PUZZLE_DAYS = 30;
    public const int FATIGUE_ASKS = 3;
    public const int FATIGUE_DAYS = 30;
    public const int ANSWERED_BEFORE_DAYS = 180;
    // No wave once the question is older than this
    public const int ROUTABLE_DAYS = 30;

    public function __construct(
        private Connection $database,
        private PuzzleQaFeature $puzzleQaFeature,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Up to `$limit` player ids, best first. Empty for a question that is gone, deleted or on a puzzle that is no
     * longer open.
     *
     * @return list<string>
     */
    public function candidatesFor(string $questionId, int $limit = self::WAVE_SIZE): array
    {
        if ($limit <= 0) {
            return [];
        }

        $now = $this->clock->now();
        $countsAsSolve = CountsAsSolve::condition('pst');
        $notRelay = IsRelayResult::notRelay('pst');
        $countryLanguage = CountryLanguage::sqlOf('p.country');
        $puzzleOpen = PuzzleQaRules::sqlPuzzleOpen('puzzle');
        $flagOn = $this->puzzleQaFeature->isOn() ? 'TRUE' : 'FALSE';
        $notNewsworthy = implode(', ', array_map(
            static fn (SolvingTimeSource $source): string => "'{$source->value}'",
            [SolvingTimeSource::Bulk, SolvingTimeSource::SpreadsheetImport, SolvingTimeSource::EventImport],
        ));
        $retiredAt = GetQuestionsForYou::RETIRED_AT;
        // An ask counts as ignored only while it still needed them: they wrote no live answer, the question is live, its
        // asker marked no live answer "This helped" and it has fewer than RETIRED_AT live answers - a question somebody
        // else settled (its card retired) or its asker deleted never tires the receiver
        $ignoredByThem = <<<SQL
NOT EXISTS (
    SELECT 1 FROM puzzle_qa_entry their_answer
    WHERE their_answer.question_id = recent_ask.question_id
        AND their_answer.player_id = recent_ask.player_id
        AND their_answer.deleted_at IS NULL
)
AND EXISTS (
    SELECT 1 FROM puzzle_qa_entry asked_question
    WHERE asked_question.id = recent_ask.question_id
        AND asked_question.deleted_at IS NULL
        AND NOT EXISTS (
            SELECT 1 FROM puzzle_qa_entry settled_answer
                INNER JOIN puzzle_qa_helpful settled_mark ON settled_mark.entry_id = settled_answer.id AND settled_mark.player_id = asked_question.player_id
            WHERE settled_answer.question_id = asked_question.id AND settled_answer.deleted_at IS NULL
        )
        AND (
            SELECT COUNT(other_answer.id) FROM puzzle_qa_entry other_answer
            WHERE other_answer.question_id = asked_question.id AND other_answer.deleted_at IS NULL
        ) < {$retiredAt}
)
SQL;

        // Every condition reads the candidate `p`; the solvers come from the puzzle's results (index on puzzle_id), the
        // pair/team members unnested from those rows only
        $sql = <<<SQL
WITH q AS (
    SELECT question.id, question.puzzle_id, question.player_id AS asker_id, question.language
    FROM puzzle_qa_entry question
        INNER JOIN puzzle ON puzzle.id = question.puzzle_id
    WHERE question.id = :questionId
        AND question.kind = 'question'
        AND question.deleted_at IS NULL
        AND question.player_id IS NOT NULL
        AND {$puzzleOpen}
),
solves AS (
    SELECT pst.player_id, pst.team, pst.finished_at
    FROM puzzle_solving_time pst
        INNER JOIN q ON q.puzzle_id = pst.puzzle_id
    WHERE {$countsAsSolve}
        AND {$notRelay}
        AND pst.suspicious = false
),
solver AS (
    SELECT solver_id, MAX(finished_at) AS last_finished_at
    FROM (
        SELECT solves.player_id AS solver_id, solves.finished_at FROM solves WHERE solves.player_id IS NOT NULL
        UNION ALL
        SELECT (member.player ->> 'player_id')::UUID, solves.finished_at
        FROM solves
            CROSS JOIN LATERAL json_array_elements(solves.team -> 'puzzlers') AS member(player)
        WHERE solves.team IS NOT NULL
            AND member.player ->> 'player_id' IS NOT NULL
    ) every_solver
    GROUP BY solver_id
)
SELECT p.id::text
FROM solver
    CROSS JOIN q
    INNER JOIN player p ON p.id = solver.solver_id
    INNER JOIN player asker ON asker.id = q.asker_id
    LEFT JOIN feed_settings fs ON fs.player_id = p.id
WHERE p.id <> q.asker_id
    AND ({$flagOn} OR p.is_admin)
    AND COALESCE((fs.kinds ->> 'questions')::boolean, true)
    AND NOT COALESCE(fs.hidden_player_ids @> jsonb_build_array(CAST(q.asker_id AS TEXT)), false)
    AND NOT EXISTS (
        SELECT 1 FROM user_block ub
        WHERE (ub.blocker_id = p.id AND ub.blocked_id = q.asker_id)
            OR (ub.blocker_id = q.asker_id AND ub.blocked_id = p.id)
    )
    -- Active: took part in a newsworthy result in the last ACTIVE_DAYS (tracker or registered member)
    AND EXISTS (
        SELECT 1 FROM puzzle_solving_time active
        WHERE active.tracked_at >= :activeSince
            AND (active.created_via IS NULL OR active.created_via NOT IN ({$notNewsworthy}))
            AND (
                active.player_id = p.id
                OR (active.team IS NOT NULL AND (active.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(p.id AS TEXT))))
            )
    )
    -- Caps: never twice per question, ASKS_PER_DAY in 24 hours, ASKS_PER_WEEK in 7 days, once per puzzle in SAME_PUZZLE_DAYS
    AND NOT EXISTS (SELECT 1 FROM puzzle_question_ask a WHERE a.question_id = q.id AND a.player_id = p.id)
    AND (SELECT COUNT(a.question_id) FROM puzzle_question_ask a WHERE a.player_id = p.id AND a.asked_at >= :daySince) < :asksPerDay
    AND (SELECT COUNT(a.question_id) FROM puzzle_question_ask a WHERE a.player_id = p.id AND a.asked_at >= :weekSince) < :asksPerWeek
    AND NOT EXISTS (
        SELECT 1
        FROM puzzle_question_ask a
            INNER JOIN puzzle_qa_entry asked_question ON asked_question.id = a.question_id
        WHERE a.player_id = p.id
            AND a.asked_at >= :samePuzzleSince
            AND asked_question.puzzle_id = q.puzzle_id
    )
    -- Fatigue: the last FATIGUE_ASKS asks all ignored by them (still needed them, no answer of theirs), the last of them within FATIGUE_DAYS
    AND NOT (
        (SELECT COUNT(recent_ask.question_id) FROM (
            SELECT a.question_id, a.player_id, a.asked_at FROM puzzle_question_ask a
            WHERE a.player_id = p.id
            ORDER BY a.asked_at DESC
            LIMIT :fatigueAsks
        ) recent_ask WHERE {$ignoredByThem}) >= :fatigueAsks
        AND EXISTS (SELECT 1 FROM puzzle_question_ask a WHERE a.player_id = p.id AND a.asked_at >= :fatigueSince)
    )
ORDER BY
    (q.language = SUBSTRING(COALESCE(p.locale, '') FROM 1 FOR 2) OR q.language = {$countryLanguage}) IS TRUE DESC,
    COALESCE(asker.favorite_players::jsonb @> jsonb_build_array(CAST(p.id AS TEXT)), false) DESC,
    solver.last_finished_at DESC NULLS LAST,
    EXISTS (
        SELECT 1 FROM puzzle_qa_entry helped
        WHERE helped.player_id = p.id AND helped.kind = 'answer' AND helped.deleted_at IS NULL AND helped.created_at >= :answeredSince
    ) DESC,
    random()
LIMIT :limit
SQL;

        /** @var list<string> $ids */
        $ids = $this->database->executeQuery($sql, [
            'questionId' => $questionId,
            'now' => $now->format('Y-m-d H:i:s'),
            'activeSince' => self::ago($now, self::ACTIVE_DAYS . ' days'),
            'daySince' => self::ago($now, '24 hours'),
            'weekSince' => self::ago($now, '7 days'),
            'samePuzzleSince' => self::ago($now, self::SAME_PUZZLE_DAYS . ' days'),
            'fatigueSince' => self::ago($now, self::FATIGUE_DAYS . ' days'),
            'answeredSince' => self::ago($now, self::ANSWERED_BEFORE_DAYS . ' days'),
            'asksPerDay' => self::ASKS_PER_DAY,
            'asksPerWeek' => self::ASKS_PER_WEEK,
            'fatigueAsks' => self::FATIGUE_ASKS,
            'limit' => $limit,
        ])->fetchFirstColumn();

        return $ids;
    }

    /**
     * Records the ask of one receiver, unless a cap was reached meanwhile by another question routed at the same moment:
     * the receiver's caps are read again under a transaction-scoped advisory lock on the receiver. True when written.
     */
    public function recordAsk(string $questionId, string $receiverId, int $wave): bool
    {
        $now = $this->clock->now();

        $this->database->executeStatement('SELECT pg_advisory_xact_lock(hashtext(:key))', ['key' => 'puzzle-qa-receiver:' . strtolower($receiverId)]);

        $sql = <<<SQL
INSERT INTO puzzle_question_ask (question_id, player_id, asked_at, wave)
SELECT :questionId, :receiverId, :now, :wave
WHERE (SELECT COUNT(a.question_id) FROM puzzle_question_ask a WHERE a.player_id = :receiverId AND a.asked_at >= :daySince) < :asksPerDay
    AND (SELECT COUNT(a.question_id) FROM puzzle_question_ask a WHERE a.player_id = :receiverId AND a.asked_at >= :weekSince) < :asksPerWeek
ON CONFLICT DO NOTHING
SQL;

        return $this->database->executeStatement($sql, [
            'questionId' => $questionId,
            'receiverId' => $receiverId,
            'now' => $now->format('Y-m-d H:i:s'),
            'wave' => $wave,
            'daySince' => self::ago($now, '24 hours'),
            'weekSince' => self::ago($now, '7 days'),
            'asksPerDay' => self::ASKS_PER_DAY,
            'asksPerWeek' => self::ASKS_PER_WEEK,
        ]) > 0;
    }

    /**
     * How many players this question was routed to so far (never shown to anybody - D-sent-line)
     */
    public function askedCount(string $questionId): int
    {
        $count = $this->database->executeQuery(
            'SELECT COUNT(question_id) FROM puzzle_question_ask WHERE question_id = :questionId',
            ['questionId' => $questionId],
        )->fetchOne();

        return is_int($count) ? $count : (int) (is_numeric($count) ? $count : 0);
    }

    private static function ago(DateTimeImmutable $now, string $interval): string
    {
        return $now->modify('-' . $interval)->format('Y-m-d H:i:s');
    }
}
