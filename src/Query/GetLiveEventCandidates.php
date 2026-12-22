<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Results\LiveEventCandidate;
use SpeedPuzzling\Web\Value\LiveEventDays;
use SpeedPuzzling\Web\Value\LiveEventRoundTime;
use SpeedPuzzling\Web\Value\OccurrenceDates;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The events "Your event is live" may point a player to around now (docs/features/live-event-shortcut.md): the ones
 * they take part in and the ones they may organise, with a round starting - or, without rounds, a declared day - within
 * WINDOW_DAYS of now. Which of them is on TODAY is decided on every page view from the clock (LiveEventDays), so this one
 * statement can be cached for minutes (LiveEventShortcuts) and the pill still turns on and off at the event's midnight.
 *
 * - Taking part: a participant row linked to the player that is going (CompetitionParticipantGoing) - a pair's or a
 *   team's members each have their own row - of a publicly visible event (IsCompetitionPubliclyVisible::SQL_CONDITION:
 *   never a draft, an unapproved or a rejected one).
 * - Organising: what GetCompetitionPermissions grants on the competition itself (creator, maintainers, the series' and
 *   the organisation's team) - never a referee, never an admin by being an admin. A draft or an event waiting for
 *   approval counts for them (they may edit it); a rejected one never (neither the event nor its series).
 * - A deleted event has no row.
 *
 * The personal competition page is offered by GetEventAttendance's rule ("Open my competition page"): an online event,
 * a round of it with online timing, the player's going row with a token whose link they confirmed for this very
 * connection.
 */
readonly final class GetLiveEventCandidates
{
    /** How far around now a round start or a declared day is read - wider than any zone's offset from UTC */
    public const int WINDOW_DAYS = 2;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<LiveEventCandidate>
     */
    public function forPlayer(string $playerId, DateTimeImmutable $now): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        $permissions = GetCompetitionPermissions::SQL;
        $going = CompetitionParticipantGoing::sql('cp');
        $publiclyVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $isOnline = EventIsOnline::sql('c', 'cs');
        $linkGoing = CompetitionParticipantGoing::sql('linked');

        $query = <<<SQL
WITH my_events AS (
    SELECT cp.competition_id, false AS organiser
    FROM competition_participant cp
    WHERE cp.player_id = :playerId AND {$going}
    UNION ALL
    SELECT CAST(perms.id AS UUID), true
    FROM ({$permissions}) perms
    WHERE perms.kind = 'competition'
),
events AS (
    SELECT my_events.competition_id, bool_or(my_events.organiser) AS organiser
    FROM my_events
    GROUP BY my_events.competition_id
)
SELECT
    c.id,
    c.name,
    c.slug,
    cs.name AS series_name,
    cs.slug AS series_slug,
    c.location_country_code AS country_code,
    cs.location_country_code AS series_country_code,
    CAST(CAST(c.date_from AS DATE) AS VARCHAR) AS date_from,
    CAST(CAST(c.date_to AS DATE) AS VARCHAR) AS date_to,
    {$isOnline} AS is_online,
    events.organiser,
    c.online_join_token AS join_token,
    (
        SELECT venue.slug FROM online_venue venue WHERE venue.organization_id = COALESCE(c.organization_id, cs.organization_id)
    ) AS venue_slug,
    (
        -- "Puzzles people bring" of the event or of its whole series: a page of the event too. Two legs, one unique
        -- index each (competition_id, series_id); a NULL series_id matches nothing
        SELECT json_agg(collections.id)
        FROM (
            SELECT ec.id FROM event_collection ec WHERE ec.competition_id = c.id
            UNION ALL
            SELECT ec.id FROM event_collection ec WHERE ec.series_id = c.series_id
        ) collections
    ) AS event_collection_ids,
    (
        -- clock_start: a stopwatch counting down or running starts the round when it says, not when the schedule did
        SELECT json_agg(json_build_object(
            'id', cr.id, 'starts_at', cr.starts_at, 'timezone', cr.timezone, 'day_known', cr.day_known,
            'start_time_known', cr.start_time_known, 'minutes_limit', cr.minutes_limit,
            'clock_start', CASE WHEN cr.stopwatch_status IN ('scheduled', 'running') THEN cr.stopwatch_started_at END
        ))
        FROM competition_round cr
        WHERE cr.competition_id = c.id
    ) AS rounds,
    (
        SELECT linked.online_token
        FROM competition_participant linked
        WHERE linked.competition_id = c.id
            AND linked.player_id = :playerId
            AND {$linkGoing}
            AND linked.online_token IS NOT NULL
            AND linked.connected_at IS NOT NULL
            AND linked.online_link_confirmed_at >= linked.connected_at
            AND {$isOnline}
            AND EXISTS (
                SELECT 1 FROM online_round
                INNER JOIN competition_round online_timing_round ON online_timing_round.id = online_round.round_id
                WHERE online_timing_round.competition_id = c.id
            )
        ORDER BY linked.id
        LIMIT 1
    ) AS compete_token
FROM events
INNER JOIN competition c ON c.id = events.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE (
        CASE WHEN events.organiser
            -- a draft or an event waiting for approval counts for who may edit it, a rejected one never
            THEN c.rejected_at IS NULL AND (cs.id IS NULL OR cs.rejected_at IS NULL)
            ELSE {$publiclyVisible}
        END
    )
    AND (
        EXISTS (
            SELECT 1 FROM competition_round near_round
            WHERE near_round.competition_id = c.id
                AND near_round.day_known
                AND near_round.starts_at BETWEEN CAST(:from AS TIMESTAMP) AND CAST(:to AS TIMESTAMP)
        )
        OR (
            NOT EXISTS (SELECT 1 FROM competition_round dated_round WHERE dated_round.competition_id = c.id AND dated_round.day_known)
            AND COALESCE(c.date_from, c.date_to) <= CAST(:to AS TIMESTAMP)
            AND COALESCE(c.date_to, c.date_from) >= CAST(:fromDay AS TIMESTAMP)
        )
    )
ORDER BY c.name, c.id
SQL;

        $utcNow = $now->setTimezone(new DateTimeZone('UTC'));

        /** @var list<array{id: string, name: string, slug: null|string, series_name: null|string, series_slug: null|string, country_code: null|string, series_country_code: null|string, date_from: null|string, date_to: null|string, is_online: bool, organiser: bool, join_token: null|string, venue_slug: null|string, event_collection_ids: null|string, rounds: null|string, compete_token: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'playerId' => $playerId,
            'from' => $utcNow->modify('-' . self::WINDOW_DAYS . ' days')->format('Y-m-d H:i:s'),
            'to' => $utcNow->modify('+' . self::WINDOW_DAYS . ' days')->format('Y-m-d H:i:s'),
            // a declared day is a date: the day before the window's start still reaches into it
            'fromDay' => $utcNow->modify('-' . (self::WINDOW_DAYS + 1) . ' days')->format('Y-m-d 00:00:00'),
        ]);

        return array_map(self::candidate(...), $rows);
    }

    /**
     * @param array{id: string, name: string, slug: null|string, series_name: null|string, series_slug: null|string, country_code: null|string, series_country_code: null|string, date_from: null|string, date_to: null|string, is_online: bool, organiser: bool, join_token: null|string, venue_slug: null|string, event_collection_ids: null|string, rounds: null|string, compete_token: null|string} $row
     */
    private static function candidate(array $row): LiveEventCandidate
    {
        /** @var list<array{id: string, starts_at: string, timezone: null|string, day_known: bool, start_time_known: bool, minutes_limit: null|int, clock_start: null|string}> $rounds */
        $rounds = $row['rounds'] !== null ? json_decode($row['rounds'], true, flags: JSON_THROW_ON_ERROR) : [];
        $roundIds = [];
        $roundDays = [];
        $roundTimes = [];
        $utc = new DateTimeZone('UTC');

        foreach ($rounds as $round) {
            $roundIds[] = strtolower($round['id']);

            // A round whose day is not known yet dates nothing (RoundDay)
            if ($round['day_known'] !== true) {
                continue;
            }

            $zone = RoundTimezone::resolve($round['timezone'], $row['country_code'], $row['series_country_code']);
            $startsAt = new DateTimeImmutable($round['starts_at'], $utc);
            $roundDays[] = ['zone' => $zone, 'day' => OccurrenceDates::localDay($startsAt, $zone)->format('Y-m-d')];
            $clockStart = $round['clock_start'] !== null ? new DateTimeImmutable($round['clock_start'], $utc) : null;

            // A stopwatch counting down or running on another day than the schedule says (started late past midnight,
            // or a day early): its day is an event day too (LiveEventDays::ofRoundDays() drops the same day twice)
            if ($clockStart !== null) {
                $roundDays[] = ['zone' => $zone, 'day' => OccurrenceDates::localDay($clockStart, $zone)->format('Y-m-d')];
            }

            // "in 6 h" / "Live" only from a start somebody typed (start_time_known = false: noon of the day, no time)
            if ($round['start_time_known'] === true) {
                $roundTimes[] = new LiveEventRoundTime(
                    startsAt: ($clockStart ?? $startsAt)->getTimestamp(),
                    zone: $zone,
                    minutesLimit: $round['minutes_limit'],
                );
            }
        }

        $days = $roundDays !== []
            ? LiveEventDays::ofRoundDays($roundDays)
            : LiveEventDays::ofDeclaredSpan(
                $row['date_from'],
                $row['date_to'],
                RoundTimezone::resolve(null, $row['country_code'], $row['series_country_code']),
            );

        return new LiveEventCandidate(
            competitionId: strtolower($row['id']),
            reference: new CompetitionReference(
                name: $row['name'],
                slug: $row['slug'],
                seriesName: $row['series_name'],
                seriesSlug: $row['series_slug'],
            ),
            isOnline: $row['is_online'],
            isOrganiser: $row['organiser'],
            competeToken: $row['compete_token'],
            joinToken: $row['join_token'],
            venueSlug: $row['venue_slug'],
            roundIds: $roundIds,
            eventCollectionIds: array_map(
                strtolower(...),
                $row['event_collection_ids'] !== null ? self::stringList($row['event_collection_ids']) : [],
            ),
            days: $days,
            roundTimes: $roundTimes,
        );
    }

    /**
     * @return list<string>
     */
    private static function stringList(string $json): array
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];
    }
}
