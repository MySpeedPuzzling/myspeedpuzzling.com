<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * Every league for the internal API's list (docs/features/internal-api.md "Leagues") - unpublished ones and those of
 * a hidden home too (admin tooling), by name; optionally of one series or organization. One statement.
 */
readonly final class GetInternalApiLeagues
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<array{id: string, name: string, slug: string, category: string, published: bool, home: array{kind: string, id: string, name: string}}>
     */
    public function all(null|string $seriesId, null|string $organizationId): array
    {
        /** @var list<array{id: string, name: string, slug: string, category: string, published: bool, series_id: null|string, organization_id: null|string, home_name: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT l.id, l.name, l.slug, l.category, l.published_at IS NOT NULL AS published, l.series_id, l.organization_id,
    COALESCE(hs.name, ho.name) AS home_name
FROM league l
LEFT JOIN competition_series hs ON hs.id = l.series_id
LEFT JOIN organization ho ON ho.id = l.organization_id
WHERE l.kind = 'season'
    AND (CAST(:seriesId AS UUID) IS NULL OR l.series_id = :seriesId)
    AND (CAST(:organizationId AS UUID) IS NULL OR l.organization_id = :organizationId)
ORDER BY LOWER(l.name), l.id
SQL, [
            'seriesId' => $seriesId,
            'organizationId' => $organizationId,
        ]);

        return array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'name' => $row['name'],
            'slug' => $row['slug'],
            'category' => $row['category'],
            'published' => $row['published'],
            'home' => [
                'kind' => $row['series_id'] !== null ? 'series' : 'organization',
                'id' => (string) ($row['series_id'] ?? $row['organization_id']),
                'name' => (string) $row['home_name'],
            ],
        ], $rows);
    }
}
