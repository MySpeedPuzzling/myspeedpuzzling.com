<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\SameEventCandidate;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\EventWizard\TypedEvent;

/**
 * What a new event is compared with while it is typed (docs/features/competitions-management/creation-wizard.md "The same
 * event twice"): the events around its day in its country (or online), and the series without a single date - a yearly
 * championship was added as one, and a rule by the day alone would never find it. Publicly visible ones
 * (IsCompetitionPubliclyVisible / IsSeriesPubliclyVisible) plus the viewer's own (the ids they may edit, passed in);
 * never a rejected one, never somebody else's draft. The names are compared by SameEventRule, not here.
 */
readonly final class GetSameEventCandidates
{
    private const int DAYS = 3;
    // A date that lasts longer (a league's weeks) is near only around its first day
    private const int MOST_DAYS_RUNNING = 7;
    private const string NO_ID = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $ownCompetitionIds events the viewer may edit
     * @param null|string $exceptId the draft being filled in
     * @return list<SameEventCandidate> the nearest day first
     */
    public function events(TypedEvent $typed, array $ownCompetitionIds, null|string $exceptId): array
    {
        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $days = self::DAYS;
        $mostDaysRunning = self::MOST_DAYS_RUNNING;
        $place = $typed->isOnline
            ? 'COALESCE(c.is_online, false) = true'
            : 'COALESCE(c.is_online, false) = false AND COALESCE(c.location_country_code, cs.location_country_code) = :country';

        /** @var list<array{id: string, name: string, shortcut: null|string, series_name: null|string, series_shortcut: null|string, date_from: string, location: null|string, country: null|string, is_online: bool, is_public: bool, is_own: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT c.id, c.name, c.shortcut, cs.name AS series_name, cs.shortcut AS series_shortcut, c.date_from,
    COALESCE(c.location, cs.location) AS location,
    COALESCE(c.location_country_code, cs.location_country_code) AS country,
    COALESCE(c.is_online, false) AS is_online,
    {$visible} AS is_public,
    c.id IN (:own) AS is_own
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE c.rejected_at IS NULL
    AND (cs.id IS NULL OR cs.rejected_at IS NULL)
    AND ({$visible} OR c.id IN (:own))
    AND c.id <> :except
    AND c.date_from IS NOT NULL
    AND (
        CAST(:day AS DATE) BETWEEN CAST(c.date_from AS DATE) - {$days} AND CAST(c.date_from AS DATE) + {$days}
        OR (
            CAST(:day AS DATE) BETWEEN CAST(c.date_from AS DATE) AND CAST(c.date_to AS DATE)
            AND CAST(c.date_to AS DATE) - CAST(c.date_from AS DATE) < {$mostDaysRunning}
        )
    )
    AND {$place}
ORDER BY ABS(CAST(:day AS DATE) - CAST(c.date_from AS DATE)), c.date_from, c.name, c.id
SQL, [
            'day' => $typed->day->format('Y-m-d'),
            'own' => $ownCompetitionIds !== [] ? $ownCompetitionIds : [self::NO_ID],
            'except' => $exceptId ?? self::NO_ID,
            ...($typed->isOnline ? [] : ['country' => $typed->countryCode]),
        ], ['own' => ArrayParameterType::STRING]);

        return array_map(static fn (array $row): SameEventCandidate => new SameEventCandidate(
            id: $row['id'],
            name: $row['name'],
            shortcut: $row['shortcut'],
            isSeries: false,
            seriesName: $row['series_name'],
            seriesShortcut: $row['series_shortcut'],
            slug: null,
            dateFrom: new DateTimeImmutable($row['date_from']),
            location: $row['location'],
            countryCode: CountryCode::fromCode($row['country']),
            isOnline: $row['is_online'],
            isPublic: $row['is_public'],
            isOwn: $row['is_own'],
        ), $rows);
    }

    /**
     * @param list<string> $ownSeriesIds series the viewer may edit
     * @return list<SameEventCandidate>
     */
    public function seriesWithoutDate(TypedEvent $typed, array $ownSeriesIds): array
    {
        $visible = IsSeriesPubliclyVisible::SQL_CONDITION;
        $place = $typed->isOnline
            ? '(cs.is_online = true OR cs.location_country_code IS NULL)'
            : '(cs.location_country_code IS NULL OR cs.location_country_code = :country)';

        /** @var list<array{id: string, name: string, shortcut: null|string, slug: string, location: null|string, country: null|string, is_online: bool, is_public: bool, is_own: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT cs.id, cs.name, cs.shortcut, cs.slug, cs.location, cs.location_country_code AS country, cs.is_online,
    {$visible} AS is_public,
    cs.id IN (:own) AS is_own
FROM competition_series cs
WHERE cs.rejected_at IS NULL
    AND ({$visible} OR cs.id IN (:own))
    AND {$place}
    AND NOT EXISTS (SELECT 1 FROM competition e WHERE e.series_id = cs.id AND e.date_from IS NOT NULL)
ORDER BY cs.name, cs.id
SQL, [
            'own' => $ownSeriesIds !== [] ? $ownSeriesIds : [self::NO_ID],
            ...($typed->isOnline ? [] : ['country' => $typed->countryCode]),
        ], ['own' => ArrayParameterType::STRING]);

        return array_map(static fn (array $row): SameEventCandidate => new SameEventCandidate(
            id: $row['id'],
            name: $row['name'],
            shortcut: $row['shortcut'],
            isSeries: true,
            seriesName: null,
            seriesShortcut: null,
            slug: $row['slug'],
            dateFrom: null,
            location: $row['location'],
            countryCode: CountryCode::fromCode($row['country']),
            isOnline: $row['is_online'],
            isPublic: $row['is_public'],
            isOwn: $row['is_own'],
        ), $rows);
    }
}
