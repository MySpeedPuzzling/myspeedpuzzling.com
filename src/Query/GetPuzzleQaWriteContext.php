<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaRules;

/**
 * The facts the Q&A write path checks (docs/features/home-feed/phase-5-puzzle-qa.md "Who may write") - each one small
 * statement, asked by the controllers (to answer before dispatching) and again by the handlers (the decision).
 */
readonly final class GetPuzzleQaWriteContext
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The puzzle takes questions and tips: it exists, is approved and not secret (D-unapproved)
     */
    public function puzzleOpen(string $puzzleId): bool
    {
        if (Uuid::isValid($puzzleId) === false) {
            return false;
        }

        $open = PuzzleQaRules::sqlPuzzleOpen('puzzle');

        return $this->database->executeQuery(
            "SELECT 1 FROM puzzle WHERE puzzle.id = :puzzleId AND {$open}",
            ['puzzleId' => $puzzleId, 'now' => $this->now()],
        )->fetchOne() !== false;
    }

    /**
     * The player solved the puzzle (the routing's rule 1): a tip needs it (D-tip-solved)
     */
    public function hasSolved(string $playerId, string $puzzleId): bool
    {
        $solved = PuzzleQaRules::sqlSolved(':playerId', ':puzzleId');

        return $this->database->executeQuery(
            "SELECT {$solved}",
            ['playerId' => $playerId, 'puzzleId' => $puzzleId],
        )->fetchOne() === true;
    }

    /**
     * The player's live question on the puzzle that has no answer the asker is shown yet (D-open-question) - its id
     */
    public function openQuestionOf(string $playerId, string $puzzleId): null|string
    {
        $answered = self::sqlHasAnswer('q');

        $id = $this->database->executeQuery(<<<SQL
SELECT q.id::text
FROM puzzle_qa_entry q
WHERE q.player_id = :playerId
    AND q.puzzle_id = :puzzleId
    AND q.kind = 'question'
    AND q.deleted_at IS NULL
    AND NOT {$answered}
ORDER BY q.created_at DESC
LIMIT 1
SQL, ['playerId' => $playerId, 'puzzleId' => $puzzleId])->fetchOne();

        return is_string($id) ? $id : null;
    }

    /**
     * The player's live tip on the puzzle - a second "Add your tip" edits it
     */
    public function liveTipOf(string $playerId, string $puzzleId): null|string
    {
        $id = $this->database->executeQuery(<<<SQL
SELECT id::text
FROM puzzle_qa_entry
WHERE player_id = :playerId
    AND puzzle_id = :puzzleId
    AND kind = 'tip'
    AND deleted_at IS NULL
ORDER BY created_at DESC
LIMIT 1
SQL, ['playerId' => $playerId, 'puzzleId' => $puzzleId])->fetchOne();

        return is_string($id) ? $id : null;
    }

    /**
     * The question has an answer its asker is shown: live, not shadowed by the asker's block - from then on the
     * question is frozen (no edit) and the asker may ask again
     */
    public function questionHasAnswer(string $questionId): bool
    {
        $answered = self::sqlHasAnswer('q');

        return $this->database->executeQuery(
            "SELECT {$answered} FROM puzzle_qa_entry q WHERE q.id = :questionId",
            ['questionId' => $questionId],
        )->fetchOne() === true;
    }

    /**
     * A question the player may answer (docs/features/home-feed/phase-5-puzzle-qa.md "Who may write"): live, its puzzle
     * open, not the player's own, and its asker not blocked by the player (a hidden question cannot be answered). The
     * asker blocking the player does NOT refuse - the shadow rule accepts the answer and shows it to its author only.
     *
     * @return null|array{puzzle_id: string, asker_id: null|string, language: string}
     */
    public function answerableQuestion(string $questionId, string $playerId): null|array
    {
        if (Uuid::isValid($questionId) === false) {
            return null;
        }

        $open = PuzzleQaRules::sqlPuzzleOpen('puzzle');

        /** @var false|array{puzzle_id: string, asker_id: null|string, language: string} $row */
        $row = $this->database->executeQuery(<<<SQL
SELECT q.puzzle_id::text AS puzzle_id, q.player_id::text AS asker_id, q.language
FROM puzzle_qa_entry q
    INNER JOIN puzzle ON puzzle.id = q.puzzle_id
WHERE q.id = :questionId
    AND q.kind = 'question'
    AND q.deleted_at IS NULL
    AND q.player_id IS NOT NULL
    AND q.player_id <> :playerId
    AND {$open}
    AND NOT EXISTS (SELECT 1 FROM user_block ub WHERE ub.blocker_id = :playerId AND ub.blocked_id = q.player_id)
SQL, ['questionId' => $questionId, 'playerId' => $playerId, 'now' => $this->now()])->fetchAssociative();

        return $row === false ? null : $row;
    }

    /**
     * The question behind `$questionAlias` has an answer its asker is shown (live, no block either way between the asker
     * and its author - the same rule as the asker's answer count on the read side and PuzzleQaNotifications::answered())
     */
    public static function sqlHasAnswer(string $questionAlias): string
    {
        $noBlock = PuzzleQaRules::sqlNoBlockEitherWay('has_answer.player_id', "{$questionAlias}.player_id");

        return <<<SQL
EXISTS (
    SELECT 1
    FROM puzzle_qa_entry has_answer
    WHERE has_answer.question_id = {$questionAlias}.id
        AND has_answer.deleted_at IS NULL
        AND {$noBlock}
)
SQL;
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
