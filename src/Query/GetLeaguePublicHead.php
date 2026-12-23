<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Results\League\LeagueHome;
use SpeedPuzzling\Web\Results\League\LeaguePublicHead;
use SpeedPuzzling\Web\Results\League\LeagueSeasonFacts;
use SpeedPuzzling\Web\Results\League\Ranking\RankingHead;
use SpeedPuzzling\Web\Value\League\LeagueKind;
use SpeedPuzzling\Web\Value\League\LeaguePlanVisibility;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The head of a league's public surfaces in ONE statement, read on every request before anything cached (leagues PUB,
 * docs/features/leagues/README.md "Public"): the league, its home with its public visibility, its member events (all
 * and the publicly visible ones - the guest cache key), whether a week counts publicly yet and the season facts of the
 * page's facts box (LeagueSeasonFacts: the counting weeks, the regular nights of publicly visible events, the teams
 * not removed and the divisions - subqueries of the same statement).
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
     * Has the league's page anything to show (`l` = the league)? A season: a week counts publicly; a ranking over time: a
     * line of points of a round that counts, or of a file whose names may be shown. The page's robots rule and the sitemap.
     */
    public static function sqlHasAnythingToShow(): string
    {
        $season = self::sqlHasCountedWeek();
        $inRanking = GetRankingRounds::sqlInRanking();
        $leftOut = GetRankingRounds::sqlLeftOut();

        return <<<SQL
(CASE WHEN l.kind = 'rolling' THEN (
    EXISTS (SELECT 1 FROM league_ranking_point hr_p INNER JOIN league_ranking_import hr_i ON hr_i.id = hr_p.import_id WHERE hr_p.league_id = l.id AND hr_p.person_id IS NOT NULL AND hr_i.names_public_at IS NOT NULL)
    OR EXISTS (
        SELECT 1 FROM league_ranking_point hr_p
        INNER JOIN competition_round cr ON cr.id = hr_p.round_id
        INNER JOIN competition c ON c.id = cr.competition_id
        LEFT JOIN competition_series cs ON cs.id = c.series_id
        WHERE hr_p.league_id = l.id AND hr_p.person_id IS NOT NULL AND {$inRanking} AND NOT {$leftOut}
    )
) ELSE {$season} END)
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
        $hasCountedWeek = self::sqlHasAnythingToShow();
        $inRanking = GetRankingRounds::sqlInRanking();
        $leftOut = GetRankingRounds::sqlLeftOut();
        $memberVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $homeOrganizationName = self::sqlHomeOrganizationName();

        /** @var false|array{id: string, slug: string, name: string, description: null|string, category: string, published: bool, series_id: null|string, organization_id: null|string, plan_visibility: string, home_name: null|string, home_slug: null|string, home_organization_name: null|string, home_public: bool, members: null|string, has_counted_week: bool, season_weeks: null|string, season_nights: null|string, season_teams: int|string, season_teams_in_tables: int|string, season_divisions: int|string, sides: null|string, kind: string, rules: string, ranking_changed_at: null|string, ranking_lists: null|string, home_country: null|string, ranking_rounds: null|string} $row */
        $row = $this->database->fetchAssociative(<<<SQL
SELECT
    l.id, l.slug, l.name, l.description, l.category, l.published_at IS NOT NULL AS published, l.series_id, l.organization_id, l.plan_visibility,
    COALESCE(hs.name, ho.name) AS home_name,
    COALESCE(hs.slug, ho.slug) AS home_slug,
    {$homeOrganizationName} AS home_organization_name,
    {$homePublic} AS home_public,
    (
        SELECT json_agg(DISTINCT jsonb_build_object('id', lower(c.id::text), 'public', {$memberVisible}, 'draft_name', CASE WHEN c.is_draft THEN c.name END))
        FROM league_week mw
        INNER JOIN league_week_round mx ON mx.week_id = mw.id
        INNER JOIN competition_round mr ON mr.id = mx.round_id
        INNER JOIN competition c ON c.id = mr.competition_id
        LEFT JOIN competition_series cs ON cs.id = c.series_id
        WHERE mw.league_id = l.id
    ) AS members,
    {$hasCountedWeek} AS has_counted_week,
    (
        SELECT json_agg(json_build_object('id', lower(sw.id::text), 'starts_on', sw.starts_on) ORDER BY sw.position, sw.id)
        FROM league_week sw
        WHERE sw.league_id = l.id AND sw.counts = true
    ) AS season_weeks,
    (
        SELECT json_agg(json_build_object(
            'week_id', lower(sw.id::text),
            'starts_at', sr.starts_at,
            'timezone', sr.timezone,
            'country', c.location_country_code,
            'series_country', cs.location_country_code,
            'time_known', sr.start_time_known,
            'day_known', sr.day_known,
            'place', COALESCE(sx.place, c.location)
        ) ORDER BY sr.starts_at, sr.id)
        FROM league_week sw
        INNER JOIN league_week_round sx ON sx.week_id = sw.id AND sx.make_up = false
        INNER JOIN competition_round sr ON sr.id = sx.round_id
        INNER JOIN competition c ON c.id = sr.competition_id
        LEFT JOIN competition_series cs ON cs.id = c.series_id
        WHERE sw.league_id = l.id AND sw.counts = true AND {$memberVisible}
    ) AS season_nights,
    (SELECT COUNT(*) FROM league_entrant se WHERE se.league_id = l.id AND se.removed_at IS NULL) AS season_teams,
    (
        SELECT COUNT(*) FROM league_entrant se
        WHERE se.league_id = l.id AND se.removed_at IS NULL
            AND (se.division_id IS NOT NULL OR NOT EXISTS (SELECT 1 FROM league_division sd WHERE sd.league_id = l.id))
    ) AS season_teams_in_tables,
    (SELECT COUNT(*) FROM league_division sd WHERE sd.league_id = l.id) AS season_divisions,
    (SELECT json_agg(json_build_object('id', g.id, 'name', g.name) ORDER BY g.position, g.id) FROM league_group g WHERE g.league_id = l.id) AS sides,
    l.kind, l.rules::text AS rules, l.ranking_changed_at, CASE WHEN l.kind = 'rolling' THEN (SELECT md5(string_agg(ri.id::text, ',' ORDER BY ri.id)) FROM league_ranking_import ri WHERE ri.league_id = l.id AND ri.names_public_at IS NOT NULL) END AS ranking_lists,
    COALESCE(hs.location_country_code, ho.country_code) AS home_country,
    CASE WHEN l.kind = 'rolling' THEN (
        SELECT md5(string_agg(cr.id::text, ',' ORDER BY cr.id))
        FROM (SELECT DISTINCT rp.round_id FROM league_ranking_point rp WHERE rp.league_id = l.id AND rp.round_id IS NOT NULL) ranked
        INNER JOIN competition_round cr ON cr.id = ranked.round_id
        INNER JOIN competition c ON c.id = cr.competition_id
        LEFT JOIN competition_series cs ON cs.id = c.series_id
        WHERE {$inRanking} AND NOT {$leftOut}
    ) END AS ranking_rounds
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
        $draftNames = [];
        $decoded = $row['members'] !== null ? json_decode($row['members'], true, flags: JSON_THROW_ON_ERROR) : [];

        foreach (is_array($decoded) ? $decoded : [] as $member) {
            if (!is_array($member) || !is_string($member['id'] ?? null)) {
                continue;
            }

            $members[] = $member['id'];

            if (($member['public'] ?? false) === true) {
                $public[] = $member['id'];
            } elseif (is_string($member['draft_name'] ?? null)) {
                $draftNames[$member['id']] = $member['draft_name'];
            }
        }

        sort($members);
        sort($public);
        asort($draftNames);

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
            season: LeagueSeasonFacts::fromRows(
                array_map(static fn (array $week): array => [
                    'id' => is_string($week['id'] ?? null) ? $week['id'] : '',
                    'starts_on' => is_string($week['starts_on'] ?? null) ? $week['starts_on'] : null,
                ], self::list($row['season_weeks'])),
                array_map(static fn (array $night): array => [
                    'week_id' => is_string($night['week_id'] ?? null) ? $night['week_id'] : '',
                    'starts_at' => is_string($night['starts_at'] ?? null) ? $night['starts_at'] : '1970-01-01',
                    'timezone' => is_string($night['timezone'] ?? null) ? $night['timezone'] : null,
                    'country' => is_string($night['country'] ?? null) ? $night['country'] : null,
                    'series_country' => is_string($night['series_country'] ?? null) ? $night['series_country'] : null,
                    'time_known' => ($night['time_known'] ?? true) === true,
                    'day_known' => ($night['day_known'] ?? true) === true,
                    'place' => is_string($night['place'] ?? null) ? $night['place'] : null,
                ], self::list($row['season_nights'])),
                (int) $row['season_teams'],
                (int) $row['season_divisions'],
                (int) $row['season_teams_in_tables'],
            ),
            draftMemberNames: $draftNames,
            planVisibility: LeaguePlanVisibility::from($row['plan_visibility']),
            seasonWord: self::seasonWord($row['rules']),
            ranking: $row['kind'] === LeagueKind::Rolling->value ? new RankingHead(
                rules: RankingRules::fromArray(self::decoded($row['rules'])),
                changedAt: $row['ranking_changed_at'] !== null ? new DateTimeImmutable($row['ranking_changed_at'], new DateTimeZone('UTC')) : null,
                listsKey: $row['ranking_lists'] ?? '',
                roundsKey: $row['ranking_rounds'] ?? '',
                timezone: RoundTimezone::resolve(null, $row['home_country']),
            ) : null,
            rules: $row['kind'] === LeagueKind::Rolling->value ? [] : self::decoded($row['rules']),
            sides: array_map(static fn (array $side): array => [
                'id' => is_string($side['id'] ?? null) ? $side['id'] : '',
                'name' => is_string($side['name'] ?? null) ? $side['name'] : '',
            ], self::list($row['sides'])),
        );
    }

    /**
     * What one date of the season is called (moving-divisions.md Part 4) - read leniently as LeagueRules does.
     */
    private static function seasonWord(string $rules): LeagueSeasonWord
    {
        $word = self::decoded($rules)[LeagueRules::SEASON_WORD] ?? null;

        return is_string($word) ? LeagueSeasonWord::tryFrom($word) ?? LeagueSeasonWord::Week : LeagueSeasonWord::Week;
    }

    /**
     * @return array<mixed>
     */
    private static function decoded(string $json): array
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return list<array<mixed>>
     */
    private static function list(null|string $json): array
    {
        $decoded = $json !== null ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : [];

        return array_values(array_filter(is_array($decoded) ? $decoded : [], is_array(...)));
    }
}
