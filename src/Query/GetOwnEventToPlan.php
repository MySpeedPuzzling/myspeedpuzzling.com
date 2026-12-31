<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Results\OwnEventToPlan;
use SpeedPuzzling\Web\Results\OwnRoundToPlan;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * What somebody going to an event puts into their calendar (docs/features/event-calendar.md): a publicly visible event that is
 * not online. The rounds' puzzles and the people they play with are never read.
 */
readonly final class GetOwnEventToPlan
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Null: not going, or nothing to put anywhere (not public, online)
     */
    public function of(string $competitionId, string $playerId): null|OwnEventToPlan
    {
        $going = CompetitionParticipantGoing::sql('cp');
        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $isOnline = EventIsOnline::sql('c', 'cs');
        $start = RoundStartSql::start('cr');
        $timeKnown = RoundStartSql::isTimeKnown('cr');
        $table = PersonsTableSql::name('c', 'cr', 'cpr', 'team');

        /** @var list<array{name: string, slug: null|string, series_name: null|string, series_slug: null|string, date_from: null|string, date_to: null|string, location: null|string, country: null|string, series_country: null|string, round_id: null|string, round_name: null|string, generated_name: null|string, starts_at: null|string, day_known: null|bool, time_known: null|bool, timezone: null|string, minutes_limit: null|int, table_name: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    c.name, c.slug, cs.name AS series_name, cs.slug AS series_slug, c.date_from, c.date_to,
    COALESCE(c.location, cs.location) AS location,
    c.location_country_code AS country, cs.location_country_code AS series_country,
    cr.id AS round_id, cr.name AS round_name, cr.generated_name,
    {$start} AS starts_at, {$timeKnown} AS time_known, ({$timeKnown} OR cr.day_known) AS day_known,
    cr.timezone, cr.minutes_limit,
    {$table} AS table_name
FROM competition_participant cp
INNER JOIN competition c ON c.id = cp.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
LEFT JOIN competition_participant_round cpr ON cpr.participant_id = cp.id
LEFT JOIN competition_round cr ON cr.id = cpr.round_id
LEFT JOIN competition_team team ON team.id = cpr.team_id
WHERE cp.competition_id = :competitionId
    AND cp.player_id = :playerId
    AND {$going}
    AND {$visible}
    AND NOT {$isOnline}
ORDER BY {$start} NULLS LAST, cr.id, cp.id
SQL,
            ['competitionId' => $competitionId, 'playerId' => $playerId],
        );

        if ($rows === []) {
            return null;
        }

        $event = $rows[0];
        $rounds = [];

        foreach ($rows as $row) {
            // An organiser's list may hold somebody twice
            if ($row['round_id'] === null || $row['starts_at'] === null || isset($rounds[$row['round_id']])) {
                continue;
            }

            $rounds[$row['round_id']] = new OwnRoundToPlan(
                id: $row['round_id'],
                name: (string) $row['round_name'],
                generatedName: GeneratedRoundName::fromJson($row['generated_name']),
                startsAt: new DateTimeImmutable($row['starts_at'], new DateTimeZone('UTC')),
                isDayKnown: $row['day_known'] === true,
                isTimeKnown: $row['time_known'] === true,
                timezone: RoundTimezone::resolve($row['timezone'], $row['country'], $row['series_country']),
                minutesLimit: $row['minutes_limit'],
                table: $row['table_name'],
            );
        }

        return new OwnEventToPlan(
            reference: new CompetitionReference(name: $event['name'], slug: $event['slug'], seriesName: $event['series_name'], seriesSlug: $event['series_slug']),
            firstDay: self::day($event['date_from'] ?? $event['date_to']),
            lastDay: self::day($event['date_to'] ?? $event['date_from']),
            location: $event['location'],
            country: CountryCode::fromCode($event['country'] ?? $event['series_country']),
            timezone: RoundTimezone::resolve($event['timezone'], $event['country'], $event['series_country']),
            rounds: array_values($rounds),
        );
    }

    private static function day(null|string $date): null|DateTimeImmutable
    {
        return $date !== null ? new DateTimeImmutable(substr($date, 0, 10), new DateTimeZone('UTC')) : null;
    }
}
