<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

/**
 * Whether the organisers still have to decide about somebody asked for on a free place (CompetitionTeamWish): over once whoever asked has
 * left the pair or team or the event, or the person is in it - by their account, or the one the organisers put in for the name. CompetitionTeamWish::isOver() is the same rule in PHP. The free places and
 * the round's start are the reader's to look at.
 */
final class TeammateWishWaits
{
    public static function sql(string $wish): string
    {
        return "({$wish}.declined_at IS NULL AND " . self::sqlIsCurrent($wish) . ')';
    }

    /** Also those the organisers said no to */
    public static function sqlIsCurrent(string $wish): string
    {
        return '(' . self::sqlIsAskerIn($wish) . ' AND NOT ' . self::sqlIsPersonIn($wish) . ')';
    }

    public static function sqlIsAskerIn(string $wish): string
    {
        return <<<SQL
EXISTS (
    SELECT 1
    FROM competition_participant_round asked_in
    INNER JOIN competition_participant asks ON asks.id = asked_in.participant_id
    WHERE asked_in.team_id = {$wish}.team_id AND asked_in.participant_id = {$wish}.asked_by_id AND asks.deleted_at IS NULL
)
SQL;
    }

    public static function sqlIsPersonIn(string $wish): string
    {
        return <<<SQL
EXISTS (
    SELECT 1
    FROM competition_participant_round is_in
    INNER JOIN competition_participant asked_for ON asked_for.id = is_in.participant_id
    WHERE is_in.team_id = {$wish}.team_id
        AND (asked_for.player_id = {$wish}.player_id OR asked_for.id = {$wish}.added_as_id)
        AND asked_for.deleted_at IS NULL
)
SQL;
    }
}
