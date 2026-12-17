<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Ramsey\Uuid\Uuid;

/**
 * The SQL an event's collection is read with (docs/features/collections/event-collections.md), one place for each rule.
 * `$ec` is the alias of an `event_collection` row, `$player` an SQL uuid expression; a collection's "dates" are its one
 * event, or every edition of its series.
 */
final class EventCollectionSql
{
    /**
     * Adding closes 36 hours after the last day began in UTC - the day is over everywhere by then, and nobody at an
     * evening meetup in America is told at 4 p.m. that it is over
     */
    private const string CLOSES_AFTER = '36 hours';

    /**
     * The player is going to one of its dates (CompetitionParticipantGoing)
     */
    public static function isGoing(string $ec, string $player): string
    {
        $going = CompetitionParticipantGoing::sql('ecs_participant');
        $date = self::isDateOf($ec, 'ecs_event');

        return <<<SQL
EXISTS (
    SELECT 1
    FROM competition_participant ecs_participant
    JOIN competition ecs_event ON ecs_event.id = ecs_participant.competition_id
    WHERE ecs_participant.player_id = {$player}
        AND {$date}
        AND {$going}
)
SQL;
    }

    /**
     * isGoing() to a date anybody can open: the player stands by name in a public list of participants, private profile or
     * not (GetCompetitionParticipants)
     */
    public static function isListedAsGoing(string $ec, string $player): string
    {
        $going = CompetitionParticipantGoing::sql('ecs_participant');
        $date = self::isDateOf($ec, 'c');
        $publiclyVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;

        return <<<SQL
EXISTS (
    SELECT 1
    FROM competition_participant ecs_participant
    JOIN competition c ON c.id = ecs_participant.competition_id
    LEFT JOIN competition_series cs ON cs.id = c.series_id
    WHERE ecs_participant.player_id = {$player}
        AND {$date}
        AND {$going}
        AND {$publiclyVisible}
)
SQL;
    }

    /**
     * The player was among the participants and is not going any more (left, moved to a waitlist): they bring nothing, so
     * nobody else is shown their puzzles until they are going again. Somebody who never was a participant - an organiser,
     * a chosen person - has not left.
     */
    public static function hasLeft(string $ec, string $player): string
    {
        $date = self::isDateOf($ec, 'ecs_event');
        $isGoing = self::isGoing($ec, $player);

        return <<<SQL
(EXISTS (
    SELECT 1
    FROM competition_participant ecs_participant
    JOIN competition ecs_event ON ecs_event.id = ecs_participant.competition_id
    WHERE ecs_participant.player_id = {$player}
        AND {$date}
) AND NOT {$isGoing})
SQL;
    }

    /**
     * Nothing can be added any more: every date is over (a series without a date, or an event without one, stays open).
     * A date's last day is its end or its last round, whichever is later. A series opens again with its next date. Bind :now.
     */
    public static function isOver(string $ec): string
    {
        $date = self::isDateOf($ec, 'ecs_event');
        $over = self::isDateOver('ecs_event');

        return <<<SQL
COALESCE((
    SELECT BOOL_AND({$over})
    FROM competition ecs_event
    WHERE {$date}
        AND ecs_event.rejected_at IS NULL
        AND ({$ec}.competition_id IS NOT NULL OR ecs_event.is_draft = false)
), false)
SQL;
    }

    /**
     * A block either way between the two - the viewer's side alone is HiddenPlayers
     */
    public static function isBlocked(string $viewer, string $player): string
    {
        return "EXISTS (SELECT 1 FROM user_block ecs_block WHERE (ecs_block.blocker_id = {$viewer} AND ecs_block.blocked_id = {$player})"
            . " OR (ecs_block.blocker_id = {$player} AND ecs_block.blocked_id = {$viewer}))";
    }

    /**
     * The id inlined (checked to be a uuid), NULL for a guest - every comparison with it is then not true
     */
    public static function viewer(null|string $playerId): string
    {
        if ($playerId === null || Uuid::isValid($playerId) === false) {
            return 'CAST(NULL AS UUID)';
        }

        return "CAST('" . strtolower($playerId) . "' AS UUID)";
    }

    /**
     * `$event` (a `competition` alias) is the collection's event or a date of its series
     */
    public static function isDateOf(string $ec, string $event): string
    {
        return "({$event}.id = {$ec}.competition_id OR {$event}.series_id = {$ec}.series_id)";
    }

    private static function isDateOver(string $event): string
    {
        $after = self::CLOSES_AFTER;

        return <<<SQL
COALESCE(GREATEST(
            COALESCE({$event}.date_to, {$event}.date_from)::date,
            (SELECT MAX(ecs_round.starts_at)::date FROM competition_round ecs_round WHERE ecs_round.competition_id = {$event}.id)
        )::timestamp + INTERVAL '{$after}' <= :now::timestamp, false)
SQL;
    }
}
