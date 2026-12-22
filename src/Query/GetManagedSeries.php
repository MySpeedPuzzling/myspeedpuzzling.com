<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\ManagedSeries;

/**
 * The series a player may edit (GetCompetitionPermissions - their own, the ones they maintain, their organization's),
 * never a rejected one - "New dates for one of your series?" on the creation wizard's entry and "Part of one of your
 * series?" on its Review (docs/features/competitions-management/creation-wizard.md "Your series first"). Organiser
 * tooling for the player's own rows: drafts and series waiting for approval are listed and tagged.
 */
readonly final class GetManagedSeries
{
    public function __construct(
        private Connection $database,
        private GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    /**
     * The one with the latest date first - the series being run now, before the ones that ended. $firstOrganizationId: the
     * organization the player came from has its series on top.
     *
     * @return list<ManagedSeries>
     */
    public function forPlayer(string $playerId, null|string $firstOrganizationId = null): array
    {
        $ids = $this->getCompetitionPermissions->forPlayer($playerId)->editableSeriesIds();

        if ($ids === []) {
            return [];
        }

        $query = <<<SQL
SELECT cs.id::text AS id, cs.name, cs.logo, o.name AS organization_name, cs.is_draft, cs.approved_at IS NOT NULL AS is_approved,
    editions.dates_count, cs.organization_id::text AS organization_id, cs.is_online
FROM competition_series cs
LEFT JOIN organization o ON o.id = cs.organization_id
LEFT JOIN LATERAL (
    SELECT COUNT(*) AS dates_count, MAX(c.date_from) AS latest
    FROM competition c
    WHERE c.series_id = cs.id
) editions ON true
WHERE cs.id IN (:ids) AND cs.rejected_at IS NULL
ORDER BY (cs.organization_id = CAST(:organizationId AS UUID)) IS TRUE DESC, COALESCE(editions.latest, cs.created_at) DESC NULLS LAST, cs.name, cs.id
SQL;

        /** @var list<array{id: string, name: string, logo: null|string, organization_name: null|string, is_draft: bool, is_approved: bool, dates_count: int, organization_id: null|string, is_online: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(
            $query,
            ['ids' => $ids, 'organizationId' => $firstOrganizationId],
            ['ids' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): ManagedSeries => new ManagedSeries(
            id: $row['id'],
            name: $row['name'],
            logo: $row['logo'],
            organizationName: $row['organization_name'],
            datesCount: $row['dates_count'],
            isDraft: $row['is_draft'],
            isApproved: $row['is_approved'],
            organizationId: $row['organization_id'],
            isOnline: $row['is_online'],
        ), $rows);
    }
}
