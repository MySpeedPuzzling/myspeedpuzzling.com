<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * Events and series for the site search (docs/features/site-search.md), in one statement: every publicly visible series
 * (IsSeriesPubliclyVisible) and one-time event or edition (IsCompetitionPubliclyVisible) - never a draft, an event
 * waiting for approval or a rejected one, for anybody, admins included - with what the events page's text rule reads
 * (name, its series' name, place, country, the publicly visible organizer's names). The matching itself is the events
 * page's rule in PHP (SiteSearch, EventsTextQuery): the folds of names are PHP's (SearchText::fold()), never Postgres'.
 */
readonly final class SearchEvents
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<array{
     *     kind: 'series'|'event',
     *     id: string,
     *     name: string,
     *     slug: null|string,
     *     seriesId: null|string,
     *     seriesName: null|string,
     *     seriesSlug: null|string,
     *     location: null|string,
     *     countryCode: null|CountryCode,
     *     isOnline: bool,
     *     dateFrom: null|DateTimeImmutable,
     *     dateTo: null|DateTimeImmutable,
     *     organizerName: null|string,
     *     organizerShortName: null|string,
     * }>
     */
    public function allPublic(): array
    {
        $seriesVisible = IsSeriesPubliclyVisible::SQL_CONDITION;
        $competitionVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $organizationVisible = IsOrganizationPubliclyVisible::SQL_CONDITION;

        // A stable order: the site search keeps the folds of this exact list (SiteSearchFolds, keyed by the texts), and
        // an unordered UNION would come back in another order after any UPDATE of a competition - a new key each time
        $query = <<<SQL
SELECT * FROM (
SELECT
    'series' AS kind, cs.id, cs.name, cs.slug,
    NULL AS series_id, NULL AS series_name, NULL AS series_slug,
    cs.location, cs.location_country_code AS country_code, cs.is_online,
    NULL::timestamp AS date_from, NULL::timestamp AS date_to,
    o.name AS organizer_name, o.short_name AS organizer_short_name
FROM competition_series cs
LEFT JOIN organization o ON o.id = cs.organization_id AND {$organizationVisible}
WHERE {$seriesVisible}
UNION ALL
SELECT
    'event', c.id, c.name, c.slug,
    c.series_id, cs.name, cs.slug,
    COALESCE(c.location, cs.location), COALESCE(c.location_country_code, cs.location_country_code), c.is_online,
    c.date_from, c.date_to,
    o.name, o.short_name
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
LEFT JOIN organization o ON o.id = COALESCE(c.organization_id, cs.organization_id) AND {$organizationVisible}
WHERE {$competitionVisible}
) public_events
ORDER BY kind, id
SQL;

        $rows = [];

        foreach ($this->database->executeQuery($query)->fetchAllAssociative() as $row) {
            /**
             * @var array{
             *     kind: string,
             *     id: string,
             *     name: string,
             *     slug: null|string,
             *     series_id: null|string,
             *     series_name: null|string,
             *     series_slug: null|string,
             *     location: null|string,
             *     country_code: null|string,
             *     is_online: bool|int|string,
             *     date_from: null|string,
             *     date_to: null|string,
             *     organizer_name: null|string,
             *     organizer_short_name: null|string,
             * } $row
             */
            $rows[] = [
                'kind' => $row['kind'] === 'series' ? 'series' : 'event',
                'id' => $row['id'],
                'name' => $row['name'],
                'slug' => self::text($row['slug']),
                'seriesId' => $row['series_id'],
                'seriesName' => self::text($row['series_name']),
                'seriesSlug' => self::text($row['series_slug']),
                'location' => self::text($row['location']),
                'countryCode' => CountryCode::fromCode($row['country_code']),
                'isOnline' => $row['is_online'] === true || $row['is_online'] === 1 || $row['is_online'] === '1' || $row['is_online'] === 't',
                'dateFrom' => $row['date_from'] !== null ? new DateTimeImmutable($row['date_from']) : null,
                'dateTo' => $row['date_to'] !== null ? new DateTimeImmutable($row['date_to']) : null,
                'organizerName' => self::text($row['organizer_name']),
                'organizerShortName' => self::text($row['organizer_short_name']),
            ];
        }

        return $rows;
    }

    private static function text(null|string $value): null|string
    {
        return $value !== null && trim($value) !== '' ? $value : null;
    }
}
