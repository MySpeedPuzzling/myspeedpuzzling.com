<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Results\League\LeagueLink;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionSeriesNotFound;
use SpeedPuzzling\Web\Results\CompetitionSeriesOverview;
use SpeedPuzzling\Web\Results\OrganizationRef;
use SpeedPuzzling\Web\Results\SeriesEdition;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\RoundTimezone;

readonly final class GetCompetitionSeries
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionSeriesNotFound
     */
    public function byId(string $seriesId): CompetitionSeriesOverview
    {
        $columns = self::pageColumns();
        $query = <<<SQL
SELECT {$columns}
FROM competition_series cs
LEFT JOIN organization o ON o.id = cs.organization_id
WHERE cs.id = :seriesId
SQL;

        $row = $this->database
            ->executeQuery($query, ['seriesId' => $seriesId])
            ->fetchAssociative();

        if ($row === false) {
            throw new CompetitionSeriesNotFound();
        }

        return $this->mapRow($row);
    }

    /**
     * @throws CompetitionSeriesNotFound
     */
    public function bySlug(string $slug): CompetitionSeriesOverview
    {
        $columns = self::pageColumns();
        $query = <<<SQL
SELECT {$columns}
FROM competition_series cs
LEFT JOIN organization o ON o.id = cs.organization_id
WHERE cs.slug = :slug
SQL;

        $row = $this->database
            ->executeQuery($query, ['slug' => $slug])
            ->fetchAssociative();

        if ($row === false) {
            throw new CompetitionSeriesNotFound();
        }

        return $this->mapRow($row);
    }

    /**
     * The admin approval queue - never a draft: it is submitted by publishing it (docs/features/organizations/README.md).
     *
     * @return array<CompetitionSeriesOverview>
     */
    public function allUnapproved(): array
    {
        $query = <<<SQL
SELECT cs.id, cs.name, cs.slug, cs.logo, cs.description, cs.link, cs.is_online, cs.location, cs.location_country_code, cs.added_by_player_id, cs.approved_at, cs.rejected_at,
    cs.eligibility, cs.schedule, cs.is_draft,
    p.name AS added_by_player_name
FROM competition_series cs
LEFT JOIN player p ON p.id = cs.added_by_player_id
WHERE cs.approved_at IS NULL AND cs.rejected_at IS NULL AND cs.is_draft = false
ORDER BY cs.created_at DESC NULLS LAST
SQL;

        $rows = $this->database
            ->executeQuery($query)
            ->fetchAllAssociative();

        return array_map($this->mapRow(...), $rows);
    }

    /**
     * The columns of byId() / bySlug(): the series, whether a page section shows, and its organization (`o`, LEFT JOINed
     * on cs.organization_id) - the "Organized by" byline and the logo a series without its own shows (EventLogo) ride on
     * this statement.
     */
    private static function pageColumns(): string
    {
        $shownOnPage = GetCompetitionPageSections::sqlShownOnSeriesPage('s', 'cs');
        $organizationVisible = IsOrganizationPubliclyVisible::SQL_CONDITION;
        // The public leagues living in the series (leagues PUB) - the series page links them at no statement of its own
        $publicLeagues = GetLeaguePublicHead::sqlPublicLeaguesJson('l.series_id = cs.id');
        // Whether the series has a collection of puzzles people bring - a page without one runs no statement about it
        $hasEventCollection = GetEventCollection::sqlExistsForSeries('cs');

        return <<<SQL
cs.id, cs.name, cs.slug, cs.logo, cs.description, cs.link, cs.is_online, cs.location, cs.location_country_code, cs.added_by_player_id, cs.approved_at, cs.rejected_at,
       EXISTS (SELECT 1 FROM competition_page_section s WHERE {$shownOnPage}) AS has_page_sections,
       {$hasEventCollection} AS has_event_collection,
       cs.eligibility, cs.schedule, cs.is_draft, cs.event_types,
       o.id AS organization_id, o.name AS organization_name, o.short_name AS organization_short_name, o.slug AS organization_slug,
       o.logo AS organization_logo,
       COALESCE(({$organizationVisible}), false) AS organization_public,
       {$publicLeagues} AS public_leagues
SQL;
    }

    /**
     * @return array<SeriesEdition>
     */
    public function upcomingEditions(string $seriesId): array
    {
        return $this->fetchEditions($seriesId, upcoming: true);
    }

    /**
     * @return array<SeriesEdition>
     */
    public function pastEditions(string $seriesId): array
    {
        return $this->fetchEditions($seriesId, upcoming: false);
    }

    /**
     * An edition is dated by its first round, else by its own date_from. One with neither (no date and no
     * rounds yet - a draft, or a duplicate) is listed with the upcoming ones, last: it must never vanish
     * from the series page nor from the organiser's management page.
     *
     * @return array<SeriesEdition>
     */
    private function fetchEditions(string $seriesId, bool $upcoming): array
    {
        $editionStart = 'COALESCE((SELECT MIN(cr2.starts_at) FROM competition_round cr2 WHERE cr2.competition_id = c.id), c.date_from)';
        $dateCondition = $upcoming
            ? "({$editionStart} >= :now OR {$editionStart} IS NULL)"
            : "{$editionStart} < :now";
        $order = $upcoming ? 'ASC' : 'DESC';
        $going = CompetitionParticipantGoing::sql('cp');

        $query = <<<SQL
SELECT
    c.id AS competition_id,
    c.name,
    c.slug,
    c.logo,
    c.date_from,
    c.date_to,
    c.is_draft,
    -- Hidden while the edition manages registration on MySpeedPuzzling (docs/features/competitions-management/registration.md)
    CASE WHEN c.registration_managed THEN NULL ELSE c.registration_link END AS registration_link,
    c.results_link,
    MIN(cr.starts_at) AS starts_at,
    -- Its first round's day is known (a league night may be on any day of its week - RoundDay)
    (SELECT first_cr.day_known FROM competition_round first_cr WHERE first_cr.competition_id = c.id ORDER BY first_cr.starts_at, first_cr.id LIMIT 1) AS first_day_known,
    -- An edition's rounds share one zone in practice; any of them shows its first start right
    MIN(cr.timezone) AS timezone,
    c.location_country_code,
    (SELECT tz_cs.location_country_code FROM competition_series tz_cs WHERE tz_cs.id = c.series_id) AS series_country_code,
    MIN(cr.minutes_limit) AS minutes_limit,
    COUNT(DISTINCT cr.id) AS round_count,
    -- The edition's round while it has exactly one (the series page's quick "Add puzzle", W3)
    CASE WHEN COUNT(DISTINCT cr.id) = 1 THEN MIN(cr.id::text) END AS single_round_id,
    COUNT(DISTINCT crp.id) AS puzzle_count,
    COUNT(DISTINCT cp.id) AS participant_count
FROM competition c
LEFT JOIN competition_round cr ON cr.competition_id = c.id
LEFT JOIN competition_round_puzzle crp ON crp.round_id = cr.id
LEFT JOIN competition_participant cp ON cp.competition_id = c.id AND {$going}
WHERE c.series_id = :seriesId
    AND {$dateCondition}
GROUP BY c.id
ORDER BY COALESCE(MIN(cr.starts_at), c.date_from) {$order} NULLS LAST, c.created_at, c.id
SQL;

        $now = $this->clock->now();

        $rows = $this->database
            ->executeQuery($query, [
                'seriesId' => $seriesId,
                'now' => $now->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): SeriesEdition {
            /**
             * @var array{
             *     competition_id: string,
             *     name: string,
             *     slug: null|string,
             *     logo: null|string,
             *     date_from: null|string,
             *     date_to: null|string,
             *     starts_at: null|string,
             *     first_day_known: null|bool,
             *     timezone: null|string,
             *     location_country_code: null|string,
             *     series_country_code: null|string,
             *     minutes_limit: null|int|string,
             *     round_count: int|string,
             *     single_round_id: null|string,
             *     puzzle_count: int|string,
             *     participant_count: int|string,
             *     registration_link: null|string,
             *     results_link: null|string,
             *     is_draft: bool,
             * } $row
             */
            return new SeriesEdition(
                competitionId: $row['competition_id'],
                name: $row['name'],
                editionSlug: $row['slug'],
                startsAt: $row['starts_at'] !== null ? new DateTimeImmutable($row['starts_at']) : null,
                minutesLimit: $row['minutes_limit'] !== null ? (int) $row['minutes_limit'] : null,
                roundCount: (int) $row['round_count'],
                puzzleCount: (int) $row['puzzle_count'],
                participantCount: (int) $row['participant_count'],
                registrationLink: $row['registration_link'],
                resultsLink: $row['results_link'],
                timezone: RoundTimezone::resolve($row['timezone'], $row['location_country_code'], $row['series_country_code']),
                logo: $row['logo'],
                dateFrom: $row['date_from'] !== null ? new DateTimeImmutable($row['date_from']) : null,
                dateTo: $row['date_to'] !== null ? new DateTimeImmutable($row['date_to']) : null,
                singleRoundId: $row['single_round_id'],
                isDraft: $row['is_draft'],
                firstDayKnown: $row['first_day_known'] ?? true,
            );
        }, $rows);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapRow(array $row): CompetitionSeriesOverview
    {
        /**
         * @var array{
         *     id: string,
         *     name: string,
         *     slug: null|string,
         *     logo: null|string,
         *     description: null|string,
         *     link: null|string,
         *     is_online: bool|string,
         *     location: null|string,
         *     location_country_code: null|string,
         *     added_by_player_id: null|string,
         *     approved_at: null|string,
         *     rejected_at: null|string,
         *     added_by_player_name?: null|string,
         *     has_page_sections?: bool,
         *     has_event_collection?: bool,
         *     eligibility?: null|string,
         *     schedule?: null|string,
         *     is_draft?: bool,
         *     event_types?: null|string,
         *     public_leagues?: null|string,
         * } $row
         */

        $isOnline = $row['is_online'];
        if (is_string($isOnline)) {
            $isOnline = $isOnline === 't' || $isOnline === '1' || $isOnline === 'true';
        }

        return new CompetitionSeriesOverview(
            id: $row['id'],
            name: $row['name'],
            slug: $row['slug'],
            logo: $row['logo'],
            description: $row['description'],
            link: $row['link'],
            isOnline: $isOnline,
            location: $row['location'],
            locationCountryCode: $row['location_country_code'] !== null ? CountryCode::fromCode($row['location_country_code']) : null,
            addedByPlayerId: $row['added_by_player_id'],
            approvedAt: $row['approved_at'] !== null ? new DateTimeImmutable($row['approved_at']) : null,
            rejectedAt: $row['rejected_at'] !== null ? new DateTimeImmutable($row['rejected_at']) : null,
            addedByPlayerName: $row['added_by_player_name'] ?? null,
            hasPageSections: $row['has_page_sections'] ?? false,
            hasEventCollection: $row['has_event_collection'] ?? false,
            organization: OrganizationRef::fromRow($row),
            eligibility: $row['eligibility'] ?? null,
            schedule: $row['schedule'] ?? null,
            isDraft: $row['is_draft'] ?? false,
            eventTypes: EventTypes::fromJson($row['event_types'] ?? null),
            leagues: LeagueLink::listFromJson($row['public_leagues'] ?? null),
        );
    }
}
