<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * The leagues GET /api/v1/leagues lists (docs/features/api/README.md "Leagues"): published, under a publicly visible
 * home - exactly the gate of the league's public view (LeagueReader::publicView(), GetLeagueStructure's `home_public`),
 * so a listed league never 404s; the home series' organization named only while publicly visible. By name;
 * optionally of one series, or of one organization (its own leagues and those of its series). One statement.
 */
readonly final class GetApiLeagueList
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<array{id: string, name: string, slug: string, category: string, description: null|string, home_kind: string, home_id: string, home_name: string, home_slug: null|string, home_organization_name: null|string}>
     */
    public function published(null|string $seriesId, null|string $organizationId): array
    {
        $seriesPublic = str_replace('cs.', 'hs.', IsSeriesPubliclyVisible::SQL_CONDITION);
        $organizationPublic = str_replace('o.', 'ho.', IsOrganizationPubliclyVisible::SQL_CONDITION);
        // The home series' organization is named only while it is publicly visible (like GetApiSeriesList)
        $seriesOrganizationPublic = str_replace('o.', 'hso.', IsOrganizationPubliclyVisible::SQL_CONDITION);

        /** @var list<array{id: string, name: string, slug: string, category: string, description: null|string, home_kind: string, home_id: string, home_name: string, home_slug: null|string, home_organization_name: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    l.id, l.name, l.slug, l.category, l.description,
    CASE WHEN l.series_id IS NOT NULL THEN 'series' ELSE 'organization' END AS home_kind,
    COALESCE(l.series_id, l.organization_id) AS home_id,
    COALESCE(hs.name, ho.name) AS home_name,
    COALESCE(hs.slug, ho.slug) AS home_slug,
    CASE WHEN {$seriesOrganizationPublic} THEN hso.name END AS home_organization_name
FROM league l
LEFT JOIN competition_series hs ON hs.id = l.series_id
LEFT JOIN organization hso ON hso.id = hs.organization_id
LEFT JOIN organization ho ON ho.id = l.organization_id
WHERE l.published_at IS NOT NULL AND l.kind = 'season'
    AND CASE WHEN l.series_id IS NOT NULL THEN {$seriesPublic} ELSE {$organizationPublic} END
    AND (CAST(:seriesId AS UUID) IS NULL OR l.series_id = :seriesId)
    AND (CAST(:organizationId AS UUID) IS NULL OR l.organization_id = :organizationId OR hs.organization_id = :organizationId)
ORDER BY LOWER(l.name), l.id
SQL, [
            'seriesId' => $seriesId,
            'organizationId' => $organizationId,
        ]);

        return $rows;
    }
}
