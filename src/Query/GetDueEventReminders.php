<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\DueEventReminder;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\OccurrenceDates;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * Who is to be reminded now (docs/features/event-reminders.md): players linked to somebody who is going
 * (CompetitionParticipantGoing) at a publicly visible event, never told of it before. Windows, not moments: a run that did
 * not happen is made good by the next one, and a round that moved is found at its new time.
 */
readonly final class GetDueEventReminders
{
    /** The job runs every five minutes, so people hear of a round 12 to 17 minutes before it */
    public const int ROUND_MINUTES_AT_MOST = 17;
    public const int ROUND_MINUTES_AT_LEAST = 3;

    /** The day before, by the clock of the event: late enough to pack, and daytime for most people of an online event */
    public const int EVENT_HOUR_FROM = 15;
    public const int EVENT_HOUR_UNTIL = 21;

    /**
     * The people of the online events of January and February 2027 use their phone as the camera: nothing new may reach it
     * before those are over (docs/TODO.md)
     */
    public const string ONLINE_EVENTS_FROM = '2027-03-01';

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<DueEventReminder>
     */
    public function roundsStartingSoon(DateTimeImmutable $now): array
    {
        $start = RoundStartSql::start('cr');
        $startKnown = RoundStartSql::isTimeKnown('cr');
        $going = CompetitionParticipantGoing::sql('cp');
        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $isOnline = EventIsOnline::sql('c', 'cs');
        $stopped = RoundStopwatchStatus::STOPPED;

        /** @var list<array{player_id: string, participant_id: string, round_id: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT DISTINCT ON (cp.player_id, cr.id) cp.player_id, cp.id AS participant_id, cr.id AS round_id
FROM competition_round cr
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
INNER JOIN competition_participant_round cpr ON cpr.round_id = cr.id
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
WHERE {$start} BETWEEN CAST(:from AS TIMESTAMP) AND CAST(:to AS TIMESTAMP)
    AND {$startKnown}
    AND cr.stopwatch_status IS DISTINCT FROM '{$stopped}'
    AND cp.player_id IS NOT NULL
    AND {$going}
    AND {$visible}
    AND (CAST(:onlineToo AS BOOLEAN) OR NOT {$isOnline})
    AND NOT EXISTS (
        SELECT 1 FROM notification told
        WHERE told.target_competition_round_id = cr.id
            AND told.player_id = cp.player_id
            AND told.type = :type
            -- Moved to much later after they were told: told again
            AND told.notified_at > {$start} - INTERVAL '2 hours'
    )
ORDER BY cp.player_id, cr.id, cp.id
SQL,
            [
                'from' => self::utc($now->modify('+' . self::ROUND_MINUTES_AT_LEAST . ' minutes')),
                'to' => self::utc($now->modify('+' . self::ROUND_MINUTES_AT_MOST . ' minutes')),
                'onlineToo' => self::isOnlineToo($now) ? 'true' : 'false',
                'type' => NotificationType::RoundStartsSoon->value,
            ],
        );

        return array_map(static fn (array $row): DueEventReminder => new DueEventReminder($row['player_id'], $row['participant_id'], $row['round_id']), $rows);
    }

    /**
     * The first day of the person's own rounds; of the event, when they are in none (yet)
     *
     * @return list<DueEventReminder>
     */
    public function eventsTomorrow(DateTimeImmutable $now): array
    {
        $going = CompetitionParticipantGoing::sql('cp');
        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $isOnline = EventIsOnline::sql('c', 'cs');

        /** @var list<array{player_id: string, participant_id: string, competition_id: string, date_from: null|string, country: null|string, series_country: null|string, has_entry: bool, own_round_id: null|string, own_starts_at: null|string, own_timezone: null|string, has_round: bool, first_starts_at: null|string, first_timezone: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    cp.player_id, cp.id AS participant_id, c.id AS competition_id, c.date_from,
    c.location_country_code AS country, cs.location_country_code AS series_country,
    EXISTS (SELECT 1 FROM competition_participant_round entry WHERE entry.participant_id = cp.id) AS has_entry,
    own.id AS own_round_id, own.starts_at AS own_starts_at, own.timezone AS own_timezone,
    EXISTS (SELECT 1 FROM competition_round any_round WHERE any_round.competition_id = c.id) AS has_round,
    first.starts_at AS first_starts_at, first.timezone AS first_timezone
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
INNER JOIN competition_participant cp ON cp.competition_id = c.id
LEFT JOIN LATERAL (
    SELECT own_round.id, own_round.starts_at, own_round.timezone
    FROM competition_participant_round cpr
    INNER JOIN competition_round own_round ON own_round.id = cpr.round_id
    WHERE cpr.participant_id = cp.id AND own_round.day_known
    ORDER BY own_round.starts_at, own_round.id
    LIMIT 1
) own ON true
LEFT JOIN LATERAL (
    SELECT first_round.starts_at, first_round.timezone
    FROM competition_round first_round
    WHERE first_round.competition_id = c.id AND first_round.day_known
    ORDER BY first_round.starts_at, first_round.id
    LIMIT 1
) first ON true
WHERE cp.player_id IS NOT NULL
    AND {$going}
    AND {$visible}
    AND (CAST(:onlineToo AS BOOLEAN) OR NOT {$isOnline})
    AND (
        c.date_from BETWEEN CAST(:from AS TIMESTAMP) AND CAST(:to AS TIMESTAMP)
        OR EXISTS (
            SELECT 1 FROM competition_round near_round
            WHERE near_round.competition_id = c.id AND near_round.day_known
                AND near_round.starts_at BETWEEN CAST(:from AS TIMESTAMP) AND CAST(:to AS TIMESTAMP)
        )
    )
    AND NOT EXISTS (
        SELECT 1 FROM notification told
        -- Of the event, not of this row: an organiser's list may hold them twice
        WHERE told.target_competition_participant_id IN (
                SELECT listed.id FROM competition_participant listed WHERE listed.competition_id = c.id AND listed.player_id = cp.player_id
            )
            AND told.player_id = cp.player_id
            AND told.type = :type
            -- Put off after they were told: told again
            AND told.notified_at > CAST(:toldSince AS TIMESTAMP)
    )
ORDER BY cp.player_id, c.id, own.starts_at NULLS LAST, cp.id
SQL,
            [
                // Wider than any zone's offset from UTC; the day itself is decided below
                'from' => self::utc($now->modify('-1 day')),
                'to' => self::utc($now->modify('+3 days')),
                'toldSince' => self::utc($now->modify('-2 days')),
                'onlineToo' => self::isOnlineToo($now) ? 'true' : 'false',
                'type' => NotificationType::EventTomorrow->value,
            ],
        );

        $due = [];

        foreach ($rows as $row) {
            $isOwn = $row['own_starts_at'] !== null;
            $startsAt = $row['own_starts_at'] ?? $row['first_starts_at'];

            // In rounds whose day nobody knows yet, or the event has only such ones
            if ($isOwn === false && ($row['has_entry'] || ($startsAt === null && $row['has_round']))) {
                continue;
            }

            $zone = RoundTimezone::resolve($isOwn ? $row['own_timezone'] : $row['first_timezone'], $row['country'], $row['series_country']);
            $localNow = $now->setTimezone(new DateTimeZone($zone));
            $hour = (int) $localNow->format('G');

            if ($hour < self::EVENT_HOUR_FROM || $hour >= self::EVENT_HOUR_UNTIL) {
                continue;
            }

            $day = $startsAt !== null
                ? OccurrenceDates::localDay(new DateTimeImmutable($startsAt, new DateTimeZone('UTC')), $zone)->format('Y-m-d')
                : substr((string) $row['date_from'], 0, 10);

            if ($day !== $localNow->modify('+1 day')->format('Y-m-d')) {
                continue;
            }

            // Listed twice at one event: told once, of the earlier round
            $due[$row['player_id'] . $row['competition_id']] ??= new DueEventReminder($row['player_id'], $row['participant_id'], $row['own_round_id']);
        }

        return array_values($due);
    }

    /**
     * Whether anything may come to the phones of people in an online event yet
     */
    public static function isOnlineToo(DateTimeImmutable $now): bool
    {
        return $now >= new DateTimeImmutable(self::ONLINE_EVENTS_FROM, new DateTimeZone('UTC'));
    }

    private static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
