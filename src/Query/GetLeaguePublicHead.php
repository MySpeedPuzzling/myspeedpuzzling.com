<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Results\League\LeagueHome;
use SpeedPuzzling\Web\Results\League\LeaguePublicHead;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * The head of a league's public surfaces in ONE statement, read on every request before anything cached (leagues PUB,
 * docs/features/leagues/README.md "Public"): the league, its home with its public visibility, its member events (all
 * and the publicly visible ones - the guest cache key) and whether a week counts publicly yet.
 *
 * Visibility is decided here (IsSeriesPubliclyVisible / IsOrganizationPubliclyVisible for the home,
 * IsCompetitionPubliclyVisible for every member event); callers 404 a league that is not isPublic().
 */
readonly final class GetLeaguePublicHead
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * A week counts publicly (`l` = the league): a counting week with at least one regular round, every regular round of
     * it published and of a publicly visible event. One predicate for the page's robots rule and the sitemap - the
     * sitemap never lists a page that says noindex. Per week (not per week and division): never looser than the page.
     */
    public static function sqlHasCountedWeek(): string
    {
        // The visibility rule verbatim: the subquery's own `c` / `cs` shadow any outer alias of the same name
        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;

        return <<<SQL
EXISTS (
    SELECT 1 FROM league_week hcw_w
    WHERE hcw_w.league_id = l.id AND hcw_w.counts = true
        AND EXISTS (SELECT 1 FROM league_week_round hcw_x WHERE hcw_x.week_id = hcw_w.id AND hcw_x.make_up = false)
        AND NOT EXISTS (
            SELECT 1
            FROM league_week_round hcw_x
            INNER JOIN competition_round hcw_r ON hcw_r.id = hcw_x.round_id
            INNER JOIN competition c ON c.id = hcw_r.competition_id
            LEFT JOIN competition_series cs ON cs.id = c.series_id
            WHERE hcw_x.week_id = hcw_w.id AND hcw_x.make_up = false
                AND (hcw_r.results_published_at IS NULL OR NOT {$visible})
        )
)
SQL;
    }

    /**
     * The home's public visibility of a league row `l` - the visibility rules verbatim in subqueries of their own
     * (their `cs` / `o` shadow any outer alias of the same name).
     */
    public static function sqlHomePublic(): string
    {
        $seriesPublic = IsSeriesPubliclyVisible::SQL_CONDITION;
        $organizationPublic = IsOrganizationPubliclyVisible::SQL_CONDITION;

        return <<<SQL
(CASE WHEN l.series_id IS NOT NULL
    THEN EXISTS (SELECT 1 FROM competition_series cs WHERE cs.id = l.series_id AND {$seriesPublic})
    ELSE EXISTS (SELECT 1 FROM organization o WHERE o.id = l.organization_id AND {$organizationPublic})
END)
SQL;
    }

    /**
     * The organization of a league's home series named publicly - only when it is public itself (a public series may
     * sit under a draft or unapproved organization). Needs `hs` (the home series).
     */
    public static function sqlHomeOrganizationName(): string
    {
        $organizationPublic = IsOrganizationPubliclyVisible::SQL_CONDITION;

        return "(SELECT o.name FROM organization o WHERE o.id = hs.organization_id AND {$organizationPublic})";
    }

    /**
     * The public leagues matching `$condition` (on `l`) as a JSON list `[{name, slug}]` (null = none), ordered by name - a
     * subquery the event, series and organization pages add to the statement they run anyway (+0 statements): published
     * and with a publicly visible home only (LeagueLink::listFromJson()).
     */
    public static function sqlPublicLeaguesJson(string $condition): string
    {
        $homePublic = self::sqlHomePublic();

        return <<<SQL
(
    SELECT json_agg(json_build_object('name', l.name, 'slug', l.slug) ORDER BY l.name, l.id)
    FROM league l
    WHERE l.published_at IS NOT NULL AND {$homePublic} AND ({$condition})
)
SQL;
    }

    /**
     * @throws LeagueNotFound
     */
    public function bySlug(string $slug): LeaguePublicHead
    {
        return $this->read('l.slug = :key', $slug);
    }

    /**
     * @throws LeagueNotFound
     */
    public function byId(string $leagueId): LeaguePublicHead
    {
        if (Uuid::isValid($leagueId) === false) {
            throw new LeagueNotFound();
        }

        return $this->read('l.id = :key', $leagueId);
    }

    /**
     * @throws LeagueNotFound
     */
    private function read(string $where, string $key): LeaguePublicHead
    {
        $homePublic = self::sqlHomePublic();
        $hasCountedWeek = self::sqlHasCountedWeek();
        $memberVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $homeOrganizationName = self::sqlHomeOrganizationName();

        /** @var false|array{id: string, slug: string, name: string, description: null|string, category: string, published: bool, series_id: null|string, organization_id: null|string, home_name: null|string, home_slug: null|string, home_organization_name: null|string, home_public: bool, members: null|string, has_counted_week: bool} $row */
        $row = $this->database->fetchAssociative(<<<SQL
SELECT
    l.id, l.slug, l.name, l.description, l.category, l.published_at IS NOT NULL AS published, l.series_id, l.organization_id,
    COALESCE(hs.name, ho.name) AS home_name,
    COALESCE(hs.slug, ho.slug) AS home_slug,
    {$homeOrganizationName} AS home_organization_name,
    {$homePublic} AS home_public,
    (
        SELECT json_agg(DISTINCT jsonb_build_object('id', lower(c.id::text), 'public', {$memberVisible}))
        FROM league_week mw
        INNER JOIN league_week_round mx ON mx.week_id = mw.id
        INNER JOIN competition_round mr ON mr.id = mx.round_id
        INNER JOIN competition c ON c.id = mr.competition_id
        LEFT JOIN competition_series cs ON cs.id = c.series_id
        WHERE mw.league_id = l.id
    ) AS members,
    {$hasCountedWeek} AS has_counted_week
FROM league l
LEFT JOIN competition_series hs ON hs.id = l.series_id
LEFT JOIN organization ho ON ho.id = l.organization_id
WHERE {$where}
SQL, ['key' => $key]);

        if ($row === false || $row['home_name'] === null) {
            throw new LeagueNotFound();
        }

        $members = [];
        $public = [];
        $decoded = $row['members'] !== null ? json_decode($row['members'], true, flags: JSON_THROW_ON_ERROR) : [];

        foreach (is_array($decoded) ? $decoded : [] as $member) {
            if (!is_array($member) || !is_string($member['id'] ?? null)) {
                continue;
            }

            $members[] = $member['id'];

            if (($member['public'] ?? false) === true) {
                $public[] = $member['id'];
            }
        }

        sort($members);
        sort($public);

        $homePublicValue = $row['home_public'] === true;

        return new LeaguePublicHead(
            id: strtolower($row['id']),
            slug: $row['slug'],
            name: $row['name'],
            description: $row['description'],
            category: RoundCategory::from($row['category']),
            published: $row['published'] === true,
            home: $row['series_id'] !== null
                ? new LeagueHome(LeagueHome::SERIES, strtolower($row['series_id']), $row['home_name'], $row['home_slug'], $row['home_organization_name'], $homePublicValue)
                : new LeagueHome(LeagueHome::ORGANIZATION, strtolower((string) $row['organization_id']), $row['home_name'], $row['home_slug'], publiclyVisible: $homePublicValue),
            memberCompetitionIds: array_values(array_unique($members)),
            publicMemberCompetitionIds: array_values(array_unique($public)),
            hasCountedWeek: $row['has_counted_week'] === true,
        );
    }
}
