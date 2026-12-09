<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

/**
 * The SQL both opt-outs share (docs/features/home-feed/phase-4-comments.md "The opt-out rules", D-pairs): no registered
 * owner of the result - the tracker or any registered pair/team member - has the given opt-out column set. One indexed
 * probe per owner on `player`'s primary key.
 */
final class OwnersOptOut
{
    public static function sqlNoOwnerOptedOut(string $pstAlias, string $column): string
    {
        return <<<SQL
NOT EXISTS (
    SELECT 1
    FROM player opted_owner
    WHERE opted_owner.{$column}
        AND (
            opted_owner.id = {$pstAlias}.player_id
            OR opted_owner.id IN (
                SELECT (opted_member.player ->> 'player_id')::UUID
                FROM json_array_elements(COALESCE({$pstAlias}.team -> 'puzzlers', '[]'::json)) AS opted_member(player)
                WHERE opted_member.player ->> 'player_id' IS NOT NULL
            )
        )
)
SQL;
    }
}
