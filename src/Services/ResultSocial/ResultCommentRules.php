<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

/**
 * The SQL of "what a viewer sees of a thread" (docs/features/home-feed/phase-4-comments.md, rules 2-4) - ONE predicate
 * for the thread, the counts and the bell, so a count never says more than the list:
 * 2. the comment is not deleted;
 * 3. its author is not hidden for the viewer (the caller's HiddenPlayers fragment, or an explicit user_block check for
 *    a reader without a session);
 * 4. no registered owner of the result blocks its author - unless the viewer is that author (the shadow rule: the
 *    blocked side's comment on the blocker's result is shown to its author only, so they cannot tell).
 * Rule 1 (the viewer may open the result and it is displayable) is the caller's.
 */
final class ResultCommentRules
{
    /**
     * @param string $commentAlias the result_comment alias
     * @param string $pstAlias the puzzle_solving_time alias of the comment's result
     * @param string $viewerSql a uuid SQL expression of the viewer (may be NULL)
     * @param string $notHiddenSql rule 3: a fragment starting with " AND" (HiddenPlayers::sqlExclude()), or ''
     */
    public static function sqlShown(string $commentAlias, string $pstAlias, string $viewerSql, string $notHiddenSql): string
    {
        $notShadowed = self::sqlNotShadowed($commentAlias, $pstAlias);

        return "({$commentAlias}.deleted_at IS NULL{$notHiddenSql} AND ({$commentAlias}.player_id = {$viewerSql} IS TRUE OR {$notShadowed}))";
    }

    /**
     * Rule 4 alone: no registered owner of the result (the tracker or a pair/team member) blocks the comment's author
     */
    public static function sqlNotShadowed(string $commentAlias, string $pstAlias): string
    {
        return <<<SQL
NOT EXISTS (
    SELECT 1
    FROM user_block shadow_block
    WHERE shadow_block.blocked_id = {$commentAlias}.player_id
        AND (
            shadow_block.blocker_id = {$pstAlias}.player_id
            OR shadow_block.blocker_id IN (
                SELECT (shadow_member.player ->> 'player_id')::UUID
                FROM json_array_elements(COALESCE({$pstAlias}.team -> 'puzzlers', '[]'::json)) AS shadow_member(player)
                WHERE shadow_member.player ->> 'player_id' IS NOT NULL
            )
        )
)
SQL;
    }

    /**
     * Rule 3 for a reader without a session (the bell, the push worker): no block either way between the reader and
     * the comment's author
     */
    public static function sqlNoBlockEitherWay(string $commentAlias, string $readerSql): string
    {
        return <<<SQL
NOT EXISTS (
    SELECT 1 FROM user_block reader_block
    WHERE (reader_block.blocker_id = {$readerSql} AND reader_block.blocked_id = {$commentAlias}.player_id)
        OR (reader_block.blocker_id = {$commentAlias}.player_id AND reader_block.blocked_id = {$readerSql})
)
SQL;
    }

    /**
     * The viewer is a registered owner of the result
     */
    public static function sqlIsOwner(string $pstAlias, string $viewerSql): string
    {
        return <<<SQL
({$viewerSql} IS NOT NULL AND ({$pstAlias}.player_id = {$viewerSql} OR EXISTS (
    SELECT 1
    FROM json_array_elements(COALESCE({$pstAlias}.team -> 'puzzlers', '[]'::json)) AS owner_member(player)
    WHERE owner_member.player ->> 'player_id' = CAST({$viewerSql} AS TEXT)
)))
SQL;
    }
}
