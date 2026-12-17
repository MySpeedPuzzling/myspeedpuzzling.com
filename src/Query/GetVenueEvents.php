<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\VenueEvent;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;

/**
 * The events an organisation's online venue checks people in to (docs/features/online-competitions/venue.md §3): its
 * online one-time events and the online editions of its series (EventIsOnline), **publicly visible only**
 * (IsCompetitionPubliclyVisible - a draft or an event waiting for approval is never named by the venue; a test run of a
 * draft uses the join link), with at least one round with online timing.
 *
 * The window: from OPENS_BEFORE_HOURS before the first online round's start (the scheduled `startsAt`, or an earlier
 * stopwatch start) until CLOSES_AFTER_HOURS after the last online round's end (its stop, else its start + time limit).
 * An event stays in it after its last round, so that people may look back: it is marked finished (`isFinished`, by the
 * rounds' clocks - stopped, or the time limit passed; a late start is not an end) and comes after the others.
 * The lounge and the watching of time-lapses (§5, §1 F) do not exist yet - they will move the end when they come.
 *
 * One statement for both lists.
 */
readonly final class GetVenueEvents
{
    public const int OPENS_BEFORE_HOURS = 3;
    public const int CLOSES_AFTER_HOURS = 6;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array{open: list<VenueEvent>, next: null|VenueEvent} the events whose window holds $now (finished
     *                                                                ones last, then by first start), and the next one
     *                                                                whose window opens later
     */
    public function ofOrganization(string $organizationId, DateTimeImmutable $now): array
    {
        if (Uuid::isValid($organizationId) === false) {
            return ['open' => [], 'next' => null];
        }

        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $online = EventIsOnline::sql('c', 'cs');
        $opensBefore = self::OPENS_BEFORE_HOURS;
        $closesAfter = self::CLOSES_AFTER_HOURS;
        $stopped = RoundStopwatchStatus::STOPPED;

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH rounds AS (
    SELECT
        c.id AS competition_id,
        c.name,
        cr.id AS round_id,
        LEAST(cr.starts_at, COALESCE(cr.stopwatch_started_at, cr.starts_at)) AS round_start,
        COALESCE(
            cr.stopwatch_stopped_at,
            COALESCE(cr.stopwatch_started_at, cr.starts_at) + make_interval(mins => COALESCE(cr.minutes_limit, 0))
        ) AS round_end,
        COALESCE(cr.stopwatch_started_at <= CAST(:now AS timestamp), false) AS has_begun,
        COALESCE(
            cr.stopwatch_status = '{$stopped}'
            OR (cr.minutes_limit > 0 AND cr.stopwatch_started_at + make_interval(mins => cr.minutes_limit) <= CAST(:now AS timestamp)),
            false
        ) AS has_ended
    FROM competition c
    LEFT JOIN competition_series cs ON cs.id = c.series_id
    INNER JOIN competition_round cr ON cr.competition_id = c.id
    INNER JOIN online_round o ON o.round_id = cr.id
    WHERE (c.organization_id = :organizationId OR cs.organization_id = :organizationId)
        AND {$visible}
        AND {$online}
),
events AS (
    SELECT
        competition_id,
        name,
        (array_agg(round_id ORDER BY round_start, round_id))[1] AS first_round_id,
        MIN(round_start) AS first_start,
        MIN(round_start) - make_interval(hours => {$opensBefore}) AS opens_at,
        MAX(round_end) + make_interval(hours => {$closesAfter}) AS closes_at,
        bool_or(has_begun) AS has_begun,
        bool_and(has_ended) AS is_finished
    FROM rounds
    GROUP BY competition_id, name
)
SELECT competition_id, name, first_round_id, first_start, opens_at, closes_at, has_begun, is_finished
FROM events
WHERE closes_at > CAST(:now AS timestamp)
ORDER BY is_finished, first_start, competition_id
SQL,
            [
                'organizationId' => strtolower($organizationId),
                'now' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        );

        $open = [];
        $next = null;

        foreach ($rows as $row) {
            /** @var array{competition_id: string, name: string, first_round_id: string, first_start: string, opens_at: string, closes_at: string, has_begun: bool, is_finished: bool} $row */
            $event = new VenueEvent(
                competitionId: strtolower($row['competition_id']),
                name: $row['name'],
                firstRoundId: strtolower($row['first_round_id']),
                firstStartsAt: new DateTimeImmutable($row['first_start']),
                opensAt: new DateTimeImmutable($row['opens_at']),
                closesAt: new DateTimeImmutable($row['closes_at']),
                hasBegun: $row['has_begun'],
                isFinished: $row['is_finished'],
            );

            if ($event->opensAt <= $now) {
                $open[] = $event;
            } elseif ($next === null) {
                $next = $event;
            }
        }

        return ['open' => $open, 'next' => $next];
    }

    /**
     * The event, when the venue checks people in to it now - the handler's check under the lock
     */
    public function openOne(string $organizationId, string $competitionId, DateTimeImmutable $now): null|VenueEvent
    {
        foreach ($this->ofOrganization($organizationId, $now)['open'] as $event) {
            if ($event->competitionId === strtolower($competitionId)) {
                return $event;
            }
        }

        return null;
    }
}
