<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleQa;

use SpeedPuzzling\Web\Query\CountsAsSolve;
use SpeedPuzzling\Web\Query\IsRelayResult;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * The SQL of "what a viewer sees of a puzzle's questions, answers and tips" (docs/features/home-feed/phase-5-puzzle-qa.md
 * "What a viewer sees") - ONE predicate for the section, the list, the question, the counts, the feed card and the bell,
 * so a count never says more than the list:
 * 1. the puzzle is approved and not secret (sqlPuzzleOpen());
 * 2. the entry is not deleted;
 * 3. its author is not hidden for the viewer (the caller's HiddenPlayers fragment, or an explicit user_block check for a
 *    reader without a session);
 * 4. answers only - the shadow rule: the question's asker does not block the answer's author, unless the viewer is that
 *    author (the blocked side's answer is shown to its author only, so they cannot tell).
 */
final class PuzzleQaRules
{
    /**
     * Rule 1: the puzzle behind `$puzzleAlias` takes questions and tips - approved and not secret at :now
     */
    public static function sqlPuzzleOpen(string $puzzleAlias): string
    {
        return "({$puzzleAlias}.approved = true AND " . PuzzleSecrecy::sqlNotSecret($puzzleAlias) . ')';
    }

    /**
     * Rules 2-4 for an entry `$entryAlias` (a puzzle_qa_entry alias) seen by `$viewerSql` (a uuid SQL expression, may be
     * NULL). `$notHiddenSql` is rule 3: a fragment starting with " AND" (HiddenPlayers::sqlExclude()), or ''.
     */
    public static function sqlShown(string $entryAlias, string $viewerSql, string $notHiddenSql): string
    {
        $notShadowed = self::sqlNotShadowed($entryAlias);

        return "({$entryAlias}.deleted_at IS NULL{$notHiddenSql} AND ({$entryAlias}.player_id = {$viewerSql} IS TRUE OR {$notShadowed}))";
    }

    /**
     * Rule 4 alone: an answer whose author the question's asker blocks is shadowed (a question or a tip never is)
     */
    public static function sqlNotShadowed(string $entryAlias): string
    {
        return <<<SQL
({$entryAlias}.question_id IS NULL OR NOT EXISTS (
    SELECT 1
    FROM puzzle_qa_entry shadow_question
        INNER JOIN user_block shadow_block ON shadow_block.blocker_id = shadow_question.player_id
    WHERE shadow_question.id = {$entryAlias}.question_id
        AND shadow_block.blocked_id = {$entryAlias}.player_id
))
SQL;
    }

    /**
     * Rule 3 for a reader without a session (the bell, the push worker): no block either way between the reader and
     * the entry's author
     */
    public static function sqlNoBlockEitherWay(string $authorColumn, string $readerSql): string
    {
        return <<<SQL
NOT EXISTS (
    SELECT 1 FROM user_block reader_block
    WHERE (reader_block.blocker_id = {$readerSql} AND reader_block.blocked_id = {$authorColumn})
        OR (reader_block.blocker_id = {$authorColumn} AND reader_block.blocked_id = {$readerSql})
)
SQL;
    }

    /**
     * "Solved it" (docs/features/home-feed/phase-5-puzzle-qa.md "Who can be asked" rule 1): the player behind
     * `$playerSql` is the tracker or a registered pair/team member of a result of the puzzle `$puzzleSql` that counts as a
     * solve - not unfinished, not a relay leg, not waiting for verification. Claimed members of imported results count.
     */
    public static function sqlSolved(string $playerSql, string $puzzleSql): string
    {
        $countsAsSolve = CountsAsSolve::condition('solved_pst');
        $notRelay = IsRelayResult::notRelay('solved_pst');

        return <<<SQL
EXISTS (
    SELECT 1
    FROM puzzle_solving_time solved_pst
    WHERE solved_pst.puzzle_id = {$puzzleSql}
        AND {$countsAsSolve}
        AND {$notRelay}
        AND solved_pst.suspicious = false
        AND (
            solved_pst.player_id = {$playerSql}
            OR (solved_pst.team IS NOT NULL AND (solved_pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST({$playerSql} AS TEXT))))
        )
)
SQL;
    }
}
