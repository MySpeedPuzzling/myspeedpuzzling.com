<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\EventReminderFacts;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The day, the time and the table a reminder names (docs/features/event-reminders.md), read when it is shown: a round that
 * moved is told with its new time. The round's puzzle is never read.
 */
readonly final class GetEventReminderFacts
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function of(string $participantId, null|string $roundId): null|EventReminderFacts
    {
        $isOnline = EventIsOnline::sql('c', 'cs');
        $start = RoundStartSql::start('cr');
        $startKnown = RoundStartSql::isTimeKnown('cr');
        $number = 'COALESCE(cpr.table_number, team.table_number)';
        $label = TableLabelSql::label('cr', $number);

        /** @var false|array{date_from: null|string, country: null|string, series_country: null|string, is_online: bool, starts_at: null|string, start_known: null|bool, timezone: null|string, table_name: null|string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    c.date_from,
    c.location_country_code AS country,
    cs.location_country_code AS series_country,
    {$isOnline} AS is_online,
    {$start} AS starts_at,
    {$startKnown} AS start_known,
    cr.timezone,
    -- Players see their table on the competitor pages: without those the numbers are the organiser's own (GetCompetitorPage)
    CASE WHEN c.competitor_pages AND cr.table_numbers_off = false THEN COALESCE({$label}, CAST({$number} AS VARCHAR)) END AS table_name
FROM competition_participant cp
INNER JOIN competition c ON c.id = cp.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
LEFT JOIN competition_round cr ON cr.id = CAST(:roundId AS UUID)
LEFT JOIN competition_participant_round cpr ON cpr.participant_id = cp.id AND cpr.round_id = cr.id
LEFT JOIN competition_team team ON team.id = cpr.team_id
WHERE cp.id = :participantId
SQL,
            ['participantId' => $participantId, 'roundId' => $roundId],
        );

        if ($row === false) {
            return null;
        }

        $zone = RoundTimezone::resolve($row['timezone'], $row['country'], $row['series_country']);
        $startsAt = $row['starts_at'] !== null ? new DateTimeImmutable($row['starts_at'], new DateTimeZone('UTC')) : null;

        return new EventReminderFacts(
            // A declared day is a date, the same one in every zone
            day: $startsAt ?? ($row['date_from'] !== null ? new DateTimeImmutable(substr($row['date_from'], 0, 10) . ' 12:00', new DateTimeZone($zone)) : null),
            startsAt: $row['start_known'] === true ? $startsAt : null,
            timezone: $zone,
            table: $row['table_name'],
            isOnline: $row['is_online'],
        );
    }
}
