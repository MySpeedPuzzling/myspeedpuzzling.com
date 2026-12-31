<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\EventOfPersonNow;
use SpeedPuzzling\Web\Results\RoundOfPersonNow;
use SpeedPuzzling\Web\Results\UnreadableEventOfPerson;
use SpeedPuzzling\Web\Value\EventAsKnown;
use SpeedPuzzling\Web\Value\EventChange;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\OccurrenceDates;
use SpeedPuzzling\Web\Value\RoundAsKnown;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Throwable;

/**
 * The events people are going to as they are now, beside what each of them was last told (docs/features/event-changed.md).
 * The same people as the reminders (GetDueEventReminders): going, publicly visible, an online event from its first day on.
 *
 * What is read is what a person reads on the site - the clock on the wall, the name of their table - not the columns behind it:
 * so no way of editing can be missed. The schedule, not the stopwatch: an organiser who starts the clock three minutes late
 * changes nothing. The round's puzzle is never read.
 *
 * @phpstan-type Row array{player_id: string, participant_id: string, competition_id: string, place: null|string, country: null|string, series_country: null|string, is_online: bool, date_from: null|string, date_to: null|string, round_id: null|string, round_name: null|string, generated_name: null|string, starts_at: null|string, day_known: null|bool, start_time_known: null|bool, timezone: null|string, stopwatch_status: null|string, table_name: null|string, just_reminded: bool, first_starts_at: null|string, first_timezone: null|string, has_round: bool, told_id: null|string, known: null|string, changes: null|string, is_waiting: bool}
 */
readonly final class GetEventsOfPeopleNow
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Everything ahead, and what was ahead when they were last told
     *
     * @param DateTimeImmutable $remindedSince a reminder from then on has just told them of its round
     *
     * @return list<EventOfPersonNow|UnreadableEventOfPerson>
     */
    public function ofEverybody(DateTimeImmutable $now, DateTimeImmutable $remindedSince): array
    {
        $going = CompetitionParticipantGoing::sql('cp');
        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $isOnline = EventIsOnline::sql('c', 'cs');

        $people = $this->read(
            <<<SQL
{$going}
    AND {$visible}
    AND (CAST(:onlineToo AS BOOLEAN) OR NOT {$isOnline})
    AND (
        c.date_from >= CAST(:ahead AS TIMESTAMP)
        OR c.date_to >= CAST(:ahead AS TIMESTAMP)
        OR EXISTS (SELECT 1 FROM competition_round ahead WHERE ahead.competition_id = c.id AND ahead.starts_at >= CAST(:ahead AS TIMESTAMP))
        OR told.known IS NOT NULL
    )
SQL,
            [
                'onlineToo' => $now >= new DateTimeImmutable(GetDueEventReminders::ONLINE_EVENTS_FROM, new DateTimeZone('UTC')) ? 'true' : 'false',
                'ahead' => self::utc($now->modify('-1 day')),
            ],
            $remindedSince,
        );

        return array_map(static function (array $rows): EventOfPersonNow|UnreadableEventOfPerson {
            try {
                return self::person($rows);
            } catch (Throwable $why) {
                return new UnreadableEventOfPerson($rows[0]['competition_id'], $rows[0]['told_id'], $why);
            }
        }, $people);
    }

    /**
     * For the words of a notice already written: who reads it and whether the event is public was decided before
     */
    public function ofPerson(string $playerId, string $competitionId): null|EventOfPersonNow
    {
        $rows = $this->read(
            'cp.player_id = :playerId AND c.id = :competitionId AND cp.deleted_at IS NULL',
            ['playerId' => $playerId, 'competitionId' => $competitionId],
        )[0] ?? null;

        return $rows !== null ? self::person($rows) : null;
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return list<non-empty-list<Row>> by person and event
     */
    private function read(string $where, array $parameters, null|DateTimeImmutable $remindedSince = null): array
    {
        $isOnline = EventIsOnline::sql('c', 'cs');
        $table = PersonsTableSql::name('c', 'cr', 'cpr', 'team');
        $reminders = "'" . NotificationType::RoundStartsSoon->value . "', '" . NotificationType::EventTomorrow->value . "'";

        /** @var list<Row> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    cp.player_id, cp.id AS participant_id, c.id AS competition_id,
    COALESCE(c.location, cs.location) AS place,
    c.location_country_code AS country, cs.location_country_code AS series_country,
    {$isOnline} AS is_online,
    c.date_from, c.date_to,
    cr.id AS round_id, cr.name AS round_name, cr.generated_name, cr.starts_at, cr.day_known, cr.start_time_known, cr.timezone, cr.stopwatch_status,
    {$table} AS table_name,
    EXISTS (
        SELECT 1 FROM notification reminder
        WHERE reminder.target_competition_participant_id = cp.id
            AND reminder.target_competition_round_id IS NOT DISTINCT FROM cr.id
            AND reminder.type IN ({$reminders})
            AND reminder.notified_at >= CAST(:remindedSince AS TIMESTAMP)
    ) AS just_reminded,
    first.starts_at AS first_starts_at, first.timezone AS first_timezone,
    EXISTS (SELECT 1 FROM competition_round any_round WHERE any_round.competition_id = c.id) AS has_round,
    told.id AS told_id, told.known, told.changes, told.waiting_changes IS NOT NULL AS is_waiting
FROM competition_participant cp
INNER JOIN competition c ON c.id = cp.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
LEFT JOIN competition_participant_round cpr ON cpr.participant_id = cp.id
LEFT JOIN competition_round cr ON cr.id = cpr.round_id
LEFT JOIN competition_team team ON team.id = cpr.team_id
LEFT JOIN event_as_told told ON told.player_id = cp.player_id AND told.competition_id = c.id
LEFT JOIN LATERAL (
    SELECT first_round.starts_at, first_round.timezone
    FROM competition_round first_round
    WHERE first_round.competition_id = c.id AND first_round.day_known
    ORDER BY first_round.starts_at, first_round.id
    LIMIT 1
) first ON true
WHERE cp.player_id IS NOT NULL
    AND {$where}
ORDER BY cp.player_id, c.id, cr.starts_at NULLS LAST, cr.id, cp.id
SQL,
            [...$parameters, 'remindedSince' => $remindedSince !== null ? self::utc($remindedSince) : 'infinity'],
        );

        $people = [];

        // An organiser's list may hold somebody twice: their rounds of both rows
        foreach ($rows as $row) {
            $people[$row['player_id'] . $row['competition_id']][] = $row;
        }

        return array_values($people);
    }

    /**
     * @param non-empty-list<Row> $rows
     */
    private static function person(array $rows): EventOfPersonNow
    {
        $first = $rows[0];
        $isOnline = $first['is_online'];
        $rounds = [];
        $endsAt = self::lastDay($first['date_to'] ?? $first['date_from']);

        foreach ($rows as $row) {
            if ($row['round_id'] === null || $row['starts_at'] === null || isset($rounds[$row['round_id']])) {
                continue;
            }

            $startsAt = new DateTimeImmutable($row['starts_at'], new DateTimeZone('UTC'));
            $local = $startsAt->setTimezone(self::zone($isOnline, $row['timezone'], $row));
            $endsAt = $endsAt === null ? $startsAt : max($endsAt, $startsAt);

            $rounds[$row['round_id']] = new RoundOfPersonNow(
                id: $row['round_id'],
                name: (string) $row['round_name'],
                generatedName: GeneratedRoundName::fromJson($row['generated_name']),
                startsAt: $startsAt,
                now: new RoundAsKnown(
                    day: $row['day_known'] === true ? $local->format('Y-m-d') : null,
                    time: $row['day_known'] === true && $row['start_time_known'] === true ? $local->format('H:i') : null,
                    table: $row['table_name'],
                ),
                clockIsSet: $row['stopwatch_status'] !== null,
                justReminded: $row['just_reminded'],
            );
        }

        $changes = $first['changes'] !== null ? json_decode($first['changes'], true, flags: JSON_THROW_ON_ERROR) : [];
        $known = $first['known'] !== null ? json_decode($first['known'], true, flags: JSON_THROW_ON_ERROR) : null;
        /** @var list<array{kind: string, round: null|string, day: bool}> $changes */
        /** @var null|array{online: bool, day: null|string, place: null|string, rounds: array<string, array{day: null|string, time: null|string, table: null|string}>} $known */

        return new EventOfPersonNow(
            playerId: $first['player_id'],
            participantId: min(array_column($rows, 'participant_id')),
            competitionId: $first['competition_id'],
            zone: self::zone($isOnline, array_values($rounds) !== [] ? $first['timezone'] : $first['first_timezone'], $first),
            now: new EventAsKnown(
                isOnline: $isOnline,
                day: $rounds === [] ? self::dayOfEvent($first) : null,
                place: $isOnline || $first['place'] === null || trim($first['place']) === '' ? null : trim($first['place']),
                rounds: array_map(static fn (RoundOfPersonNow $round): RoundAsKnown => $round->now, $rounds),
            ),
            rounds: $rounds,
            endsAt: $endsAt,
            toldId: $first['told_id'],
            known: $known !== null ? EventAsKnown::fromArray($known) : null,
            isWaiting: $first['is_waiting'],
            changes: array_map(EventChange::fromArray(...), $changes),
        );
    }

    /**
     * Of somebody in no round: the first round's, else the declared one, as in GetDueEventReminders
     *
     * @param Row $row
     */
    private static function dayOfEvent(array $row): null|string
    {
        if ($row['first_starts_at'] !== null) {
            return OccurrenceDates::localDay(
                new DateTimeImmutable($row['first_starts_at'], new DateTimeZone('UTC')),
                self::zone($row['is_online'], $row['first_timezone'], $row)->getName(),
            )->format('Y-m-d');
        }

        // It has only rounds whose day nobody knows yet
        return $row['has_round'] || $row['date_from'] === null ? null : substr($row['date_from'], 0, 10);
    }

    /**
     * @param Row $row
     */
    private static function zone(bool $isOnline, null|string $timezone, array $row): DateTimeZone
    {
        return new DateTimeZone($isOnline ? 'UTC' : RoundTimezone::resolve($timezone, $row['country'], $row['series_country']));
    }

    private static function lastDay(null|string $day): null|DateTimeImmutable
    {
        return $day === null ? null : new DateTimeImmutable(substr($day, 0, 10) . ' 23:59', new DateTimeZone('UTC'));
    }

    private static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
