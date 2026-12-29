<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosHold;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Value\EventLogo;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

/**
 * @phpstan-import-type CompetitionEventDatabaseRow from CompetitionEvent
 */
readonly final class GetCompetitionEvents
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param bool $withPhotos also whether its Photos page has something to show (CompetitionEvent::$hasPhotos) - only
     *        the event and edition pages ask (docs/features/galleries.md §5.1) - and, for the same two pages, whether
     *        a collection of puzzles people bring is on (CompetitionEvent::$hasEventCollection)
     */
    public function byId(string $competitionId, bool $withPhotos = false): CompetitionEvent
    {
        if (Uuid::isValid($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        // hasPageSections: one EXISTS in the statement every competition page runs anyway - a page without sections
        // never queries them (docs/features/competitions-management/public-page.md); hasPublishedOfficialResults the
        // same for the official results (docs/features/competitions-management/official-results.md); the published
        // standings (competition toolkit A7) ride along as JSON - pages link them at no statement of their own; so do the
        // rounds of the declared advancement steps (competition toolkit A9) - the bracket links, at no statement either
        $shownOnPage = GetCompetitionPageSections::sqlShownOnCompetitionPage('s', 'c');
        $showsOfficialResults = GetPublishedRoundResults::sqlShowsOfficialResults('official_round');
        $organizationVisible = IsOrganizationPubliclyVisible::SQL_CONDITION;
        // The public leagues holding a round of it (leagues PUB) ride along too - the "Leagues:" links cost no statement
        $publicLeagues = GetLeaguePublicHead::sqlPublicLeaguesJson('l.id IN (SELECT lw.league_id FROM competition_round lr INNER JOIN league_week_round lwr ON lwr.round_id = lr.id INNER JOIN league_week lw ON lw.id = lwr.week_id WHERE lr.competition_id = c.id)');
        // Giveaways of the event that drew (docs/features/online-competitions/venue-parts.md §6) - the pages read them only then
        // A one-time event's own organization (an edition's is its series' - GetCompetitionSeries) rides on this statement:
        // the "Organized by" byline and the logo it lends an event without its own (EventLogo) cost no query
        // (docs/features/organizations/README.md)
        // The logo it shows (EventLogo) - its own aliases: `o` above is a one-time event's own organization only
        $effectiveLogo = EventLogo::sql('c', 'logo_cs', 'logo_o');
        $effectiveLogoSource = EventLogo::sqlSource('c', 'logo_cs', 'logo_o');
        $logoOrganizationJoin = EventLogo::sqlJoinOrganization('logo_o', 'c', 'logo_cs');
        $hasPhotos = $withPhotos ? '(' . self::sqlHasPhotos() . ') AS has_photos, ' . GetEventCollection::sqlExistsForEvent('c') . ' AS has_event_collection,' : '';
        $query = <<<SQL
SELECT
    c.*,{$hasPhotos}
    EXISTS (SELECT 1 FROM competition_page_section s WHERE {$shownOnPage}) AS has_page_sections,
    EXISTS (SELECT 1 FROM online_giveaway g INNER JOIN online_giveaway_winner gw ON gw.giveaway_id = g.id WHERE g.competition_id = c.id AND g.removed_at IS NULL) AS has_giveaways,
    EXISTS (SELECT 1 FROM competition_round official_round WHERE official_round.competition_id = c.id AND {$showsOfficialResults}) AS has_published_official_results,
    (
        SELECT json_agg(json_build_object('id', s.id, 'name', s.name, 'slug', s.slug, 'category', s.category, 'round_ids', s.round_ids) ORDER BY s.position, s.created_at, s.id)
        FROM competition_standing s
        WHERE s.competition_id = c.id AND s.published_at IS NOT NULL
    ) AS published_standings,
    (
        SELECT json_agg(DISTINCT lower(step_round.id))
        FROM competition_advancement_step a
        CROSS JOIN LATERAL jsonb_array_elements_text(a.source_round_ids || a.target_round_ids) AS step_round(id)
        WHERE a.competition_id = c.id
    ) AS bracket_round_ids,
    {$publicLeagues} AS public_leagues,
    o.id AS organization_ref_id,
    o.name AS organization_ref_name,
    o.short_name AS organization_ref_short_name,
    o.slug AS organization_ref_slug,
    o.logo AS organization_ref_logo,
    COALESCE(({$organizationVisible}), false) AS organization_ref_public,
    {$effectiveLogo} AS effective_logo,
    {$effectiveLogoSource} AS effective_logo_source
FROM competition c
LEFT JOIN organization o ON o.id = c.organization_id
LEFT JOIN competition_series logo_cs ON logo_cs.id = c.series_id
{$logoOrganizationJoin}
WHERE c.id = :id
SQL;

        /** @var false|CompetitionEventDatabaseRow $data */
        $data = $this->database
            ->executeQuery($query, [
                'id' => $competitionId,
                ...($withPhotos ? ['now' => $this->clock->now()->format('Y-m-d H:i:s')] : []),
            ])
            ->fetchAssociative();

        if ($data === false) {
            throw new CompetitionNotFound();
        }

        return CompetitionEvent::fromDatabaseRow($data);
    }

    /**
     * Whether the event's Photos page has something to show (docs/features/galleries.md §5.1) - in E1 a shared finish
     * photo: a result of `c` with a cover shown to everybody (ResultPhotosVisibility::sqlShownToEveryone(): switched on,
     * not imported, the puzzle not hidden, nobody of it private), not "needs verification", not hidden by the team, of a
     * puzzle no round of the event keeps back - or an uploaded photo everybody sees, Official (E2) or Community (E3): not
     * hidden, not removed, not one held for a reveal that still holds (EventPhotosHold). For nobody in particular: the card may lead one viewer to a tab whose
     * finishes are then filtered out for them (blocks) - the page says so (accepted, §5.1). Bind :now.
     */
    private static function sqlHasPhotos(): string
    {
        $shown = ResultPhotosVisibility::sqlShownToEveryone('photo_pst', 'photo_puzzle');
        $kept = RoundPuzzleReveal::sqlCompetitionKeepsPictureJoin('photo_puzzle', 'c.id', 'photo_picture');
        $uploadShown = EventPhotosHold::sqlShownToEverybody('photo_ep');

        return <<<SQL

    EXISTS (
        SELECT 1
        FROM puzzle_solving_time photo_pst
        JOIN puzzle photo_puzzle ON photo_puzzle.id = photo_pst.puzzle_id
        {$kept}
        WHERE photo_pst.competition_id = c.id
            AND photo_pst.finished_puzzle_photo IS NOT NULL
            AND photo_pst.suspicious = false
            AND photo_pst.player_id IS NOT NULL
            AND photo_picture.kept IS NOT TRUE
            AND NOT EXISTS (
                SELECT 1 FROM event_hidden_result photo_hidden
                WHERE photo_hidden.competition_id = c.id AND photo_hidden.puzzle_solving_time_id = photo_pst.id
            )
            AND {$shown}
    )
    OR EXISTS (
        SELECT 1
        FROM event_photo photo_ep
        WHERE photo_ep.competition_id = c.id
            AND {$uploadShown}
    )
SQL;
    }

    /**
     * What a link to the competition's own page needs, whatever its kind or visibility: an edition is
     * reached through its series (CompetitionReference::routeName()).
     */
    public function referenceById(string $competitionId): CompetitionReference
    {
        if (Uuid::isValid($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $query = <<<SQL
SELECT c.name, c.slug, cs.name AS series_name, cs.slug AS series_slug
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE c.id = :id
SQL;

        /** @var false|array{name: string, slug: null|string, series_name: null|string, series_slug: null|string} $row */
        $row = $this->database
            ->executeQuery($query, [
                'id' => $competitionId,
            ])
            ->fetchAssociative();

        if ($row === false) {
            throw new CompetitionNotFound();
        }

        return new CompetitionReference(
            name: $row['name'],
            slug: $row['slug'],
            seriesName: $row['series_name'],
            seriesSlug: $row['series_slug'],
        );
    }

    /**
     * @return array<CompetitionEvent>
     */
    public function search(
        string $timePeriod = 'all',
        bool $onlineOnly = false,
        null|string $country = null,
    ): array {
        $date = $this->clock->now()->format('Y-m-d');
        $params = ['date' => $date];

        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $effectiveLogo = EventLogo::sql();
        $effectiveLogoSource = EventLogo::sqlSource();
        $organizationJoin = EventLogo::sqlJoinOrganization();
        // An event of a whole season: live on its rounds' days, upcoming while one is to come, dated by that round
        $roundDays = SeasonRoundDays::sqlJoin('season', 'c', ':date');
        $seasonIsLive = SeasonRoundDays::sqlIsLive('season');
        // Standalone (one-time) events only, publicly visible - drafts never reach the API
        $cte = <<<SQL
        WITH event_classified AS (
            SELECT c.*,
                {$effectiveLogo} AS effective_logo,
                {$effectiveLogoSource} AS effective_logo_source,
                CASE
                    WHEN season.is_season
                        THEN CASE WHEN {$seasonIsLive} THEN 'live' WHEN season.next_day IS NOT NULL THEN 'upcoming' ELSE 'past' END
                    WHEN c.date_from IS NOT NULL
                        AND :date::date BETWEEN COALESCE(c.date_from, c.date_to)::date AND COALESCE(c.date_to, c.date_from)::date
                        THEN 'live'
                    WHEN COALESCE(c.date_from, c.date_to)::date > :date::date
                        THEN 'upcoming'
                    ELSE 'past'
                END AS event_status,
                CASE WHEN season.is_season THEN COALESCE(season.next_day, season.last_day) ELSE COALESCE(c.date_from, c.date_to) END AS sort_date
            FROM competition c
            LEFT JOIN competition_series cs ON cs.id = c.series_id
            {$roundDays}
            {$organizationJoin}
            WHERE {$visible}
                AND c.series_id IS NULL
        )
        SQL;

        $whereClauses = [];

        if (in_array($timePeriod, ['live', 'upcoming', 'past'], true)) {
            $whereClauses[] = 'event_status = :status';
            $params['status'] = $timePeriod;
        }

        if ($onlineOnly) {
            $whereClauses[] = 'is_online = true';
        }

        if ($country !== null) {
            // Historic rows carry uppercase ISO codes while the UI submits lowercase.
            $whereClauses[] = 'LOWER(location_country_code) = LOWER(:country)';
            $params['country'] = $country;
        }

        $where = count($whereClauses) > 0 ? 'WHERE ' . implode(' AND ', $whereClauses) : '';

        $orderBy = match ($timePeriod) {
            'live' => 'sort_date ASC NULLS LAST',
            'upcoming' => 'sort_date ASC NULLS LAST',
            'past' => 'sort_date DESC NULLS LAST',
            default => <<<'SQL'
            CASE event_status WHEN 'live' THEN 1 WHEN 'upcoming' THEN 2 WHEN 'past' THEN 3 END ASC,
            CASE WHEN event_status != 'past' THEN sort_date END ASC NULLS LAST,
            CASE WHEN event_status = 'past' THEN sort_date END DESC NULLS LAST
            SQL,
        };

        $query = "{$cte} SELECT * FROM event_classified {$where} ORDER BY {$orderBy}";

        $data = $this->database
            ->executeQuery($query, $params)
            ->fetchAllAssociative();

        return array_map(static function (array $row): CompetitionEvent {
            /** @var CompetitionEventDatabaseRow $row */
            return CompetitionEvent::fromDatabaseRow($row);
        }, $data);
    }

    /**
     * The admin approval queue - never a draft: it is submitted by publishing it (docs/features/organizations/README.md).
     *
     * @return array<CompetitionEvent>
     */
    public function allUnapproved(): array
    {
        $query = <<<SQL
SELECT c.*, p.name AS added_by_player_name
FROM competition c
LEFT JOIN player p ON p.id = c.added_by_player_id
WHERE c.approved_at IS NULL
    AND c.rejected_at IS NULL
    AND c.series_id IS NULL
    AND c.is_draft = false
ORDER BY c.created_at DESC;
SQL;

        $data = $this->database
            ->executeQuery($query)
            ->fetchAllAssociative();

        return array_map(static function (array $row): CompetitionEvent {
            /** @var CompetitionEventDatabaseRow $row */
            return CompetitionEvent::fromDatabaseRow($row);
        }, $data);
    }
}
