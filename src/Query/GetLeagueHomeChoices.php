<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueHomeChoice;

/**
 * The homes a league can be put in by one organiser (the league's "Where does the league live?" select): the series and
 * organizations they may edit (GetCompetitionPermissions), plus the league's current home (an admin edits any league,
 * not only their own homes). Drafts included - the organiser's own; a rejected item is not offered. One statement.
 */
readonly final class GetLeagueHomeChoices
{
    public function __construct(
        private Connection $database,
        private GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    /**
     * @return list<LeagueHomeChoice> series first, then organizations, each by name
     */
    public function forPlayer(string $playerId, null|string $currentSeriesId = null, null|string $currentOrganizationId = null): array
    {
        $permissions = $this->getCompetitionPermissions->forPlayer($playerId);
        $seriesIds = $permissions->editableSeriesIds();
        $organizationIds = $permissions->organizationIds();

        if ($currentSeriesId !== null) {
            $seriesIds[] = strtolower($currentSeriesId);
        }

        if ($currentOrganizationId !== null) {
            $organizationIds[] = strtolower($currentOrganizationId);
        }

        if ($seriesIds === [] && $organizationIds === []) {
            return [];
        }

        /** @var list<array{kind: string, id: string, name: string, is_draft: bool, logo: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT 'series' AS kind, cs.id::text AS id, cs.name, cs.is_draft, NULLIF(cs.logo, '') AS logo
FROM competition_series cs
WHERE cs.id::text IN (:seriesIds) AND (cs.rejected_at IS NULL OR cs.id::text = :currentSeriesId)
UNION ALL
SELECT 'organization', o.id::text, o.name, o.is_draft, NULLIF(o.logo, '')
FROM organization o
WHERE o.id::text IN (:organizationIds) AND (o.rejected_at IS NULL OR o.id::text = :currentOrganizationId)
ORDER BY 1 DESC, 3, 2
SQL, [
            'seriesIds' => $seriesIds === [] ? [''] : array_values(array_unique($seriesIds)),
            'organizationIds' => $organizationIds === [] ? [''] : array_values(array_unique($organizationIds)),
            'currentSeriesId' => strtolower($currentSeriesId ?? ''),
            'currentOrganizationId' => strtolower($currentOrganizationId ?? ''),
        ], [
            'seriesIds' => ArrayParameterType::STRING,
            'organizationIds' => ArrayParameterType::STRING,
        ]);

        return array_map(static fn (array $row): LeagueHomeChoice => new LeagueHomeChoice($row['kind'], $row['id'], $row['name'], $row['is_draft'], $row['logo']), $rows);
    }
}
