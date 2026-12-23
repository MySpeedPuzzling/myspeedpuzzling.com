<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\CompetitionPermissions;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Everything one player may manage, in a single query per request: the event
 * listings ask the voters about every card they render, so a per-id lookup
 * would be an N+1 (Sentry WEB-BZ). The set is small - only what the player
 * owns, maintains or referees - so it is loaded whole and cached until the next request.
 *
 * Organizations (docs/features/organizations/README.md "Permissions"): its creator edits and deletes it, a maintainer
 * edits it; both have the creator's rights (edit + delete) on its series, their editions and its one-time events. The
 * organizations' collections the player is a librarian of ride along (kind `collection`; what that allows is
 * CollectionAccess's) - so a page that asks for the team asks nothing more for a librarian.
 */
final class GetCompetitionPermissions implements ResetInterface
{
    /** What the player may manage, one row each (`kind`, `id` as text, `owner`) - to join in another statement. Bind :playerId. */
    public const string SQL = <<<SQL
SELECT 'competition' AS kind, id::text AS id, true AS owner FROM competition WHERE added_by_player_id = :playerId
UNION ALL
SELECT 'competition', competition_id::text, false FROM competition_maintainer WHERE player_id = :playerId
UNION ALL
SELECT 'competition', c.id::text, true FROM competition c INNER JOIN competition_series cs ON cs.id = c.series_id WHERE cs.added_by_player_id = :playerId
UNION ALL
SELECT 'competition', c.id::text, false FROM competition c INNER JOIN competition_series_maintainer csm ON csm.competition_series_id = c.series_id WHERE csm.player_id = :playerId
UNION ALL
SELECT 'series', id::text, true FROM competition_series WHERE added_by_player_id = :playerId
UNION ALL
SELECT 'series', competition_series_id::text, false FROM competition_series_maintainer WHERE player_id = :playerId
UNION ALL
SELECT 'referee', competition_id::text, false FROM competition_referee WHERE player_id = :playerId
UNION ALL
SELECT 'league', lm.league_id::text, false FROM league_manager lm INNER JOIN league l ON l.id = lm.league_id AND l.kind = 'season' WHERE lm.player_id = :playerId
UNION ALL
SELECT 'organization', id::text, true FROM organization WHERE added_by_player_id = :playerId
UNION ALL
SELECT 'organization', organization_id::text, false FROM organization_maintainer WHERE player_id = :playerId
UNION ALL
SELECT 'collection', collection_id::text, false FROM collection_librarian WHERE player_id = :playerId
UNION ALL
SELECT 'series', cs.id::text, true FROM competition_series cs
WHERE cs.organization_id IN (SELECT o.id FROM organization o WHERE o.added_by_player_id = :playerId
                             UNION SELECT om.organization_id FROM organization_maintainer om WHERE om.player_id = :playerId)
UNION ALL
SELECT 'competition', c.id::text, true FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE COALESCE(c.organization_id, cs.organization_id) IN (SELECT o.id FROM organization o WHERE o.added_by_player_id = :playerId
                                                          UNION SELECT om.organization_id FROM organization_maintainer om WHERE om.player_id = :playerId)
SQL;

    /** @var array<string, CompetitionPermissions> */
    private array $cache = [];

    public function __construct(
        private readonly Connection $database,
    ) {
    }

    public function reset(): void
    {
        $this->cache = [];
    }

    public function forPlayer(string $playerId): CompetitionPermissions
    {
        if (isset($this->cache[$playerId])) {
            return $this->cache[$playerId];
        }

        /** @var list<array{kind: string, id: string, owner: bool}> $rows */
        $rows = $this->database
            ->executeQuery(self::SQL, ['playerId' => $playerId])
            ->fetchAllAssociative();

        $editableCompetitionIds = [];
        $deletableCompetitionIds = [];
        $editableSeriesIds = [];
        $deletableSeriesIds = [];
        $refereeCompetitionIds = [];
        $editableOrganizationIds = [];
        $deletableOrganizationIds = [];
        $librarianCollectionIds = [];
        $managedLeagueIds = [];

        foreach ($rows as $row) {
            if ($row['kind'] === 'referee') {
                $refereeCompetitionIds[$row['id']] = true;

                continue;
            }

            if ($row['kind'] === 'collection') {
                $librarianCollectionIds[$row['id']] = true;

                continue;
            }

            // The league only - nothing about an event (docs/features/leagues/managers.md)
            if ($row['kind'] === 'league') {
                $managedLeagueIds[$row['id']] = true;

                continue;
            }

            if ($row['kind'] === 'organization') {
                $editableOrganizationIds[$row['id']] = true;

                if ($row['owner'] === true) {
                    $deletableOrganizationIds[$row['id']] = true;
                }

                continue;
            }

            if ($row['kind'] === 'competition') {
                $editableCompetitionIds[$row['id']] = true;

                if ($row['owner'] === true) {
                    $deletableCompetitionIds[$row['id']] = true;
                }

                continue;
            }

            $editableSeriesIds[$row['id']] = true;

            if ($row['owner'] === true) {
                $deletableSeriesIds[$row['id']] = true;
            }
        }

        $permissions = new CompetitionPermissions(
            editableCompetitionIds: $editableCompetitionIds,
            deletableCompetitionIds: $deletableCompetitionIds,
            editableSeriesIds: $editableSeriesIds,
            deletableSeriesIds: $deletableSeriesIds,
            refereeCompetitionIds: $refereeCompetitionIds,
            editableOrganizationIds: $editableOrganizationIds,
            deletableOrganizationIds: $deletableOrganizationIds,
            librarianCollectionIds: $librarianCollectionIds,
            managedLeagueIds: $managedLeagueIds,
        );

        $this->cache[$playerId] = $permissions;

        return $permissions;
    }
}
