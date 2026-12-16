<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PlayerOrganizing;

/**
 * The organizations a player is on the team of (or created), drafts included, and whether they manage a league - the
 * same teams as GetCompetitionPermissions and GetEventsViewerData. Asked for the signed-in player only
 * (ViewerOrganizing remembers the answer): who runs what is never shown to others from here.
 */
readonly final class GetPlayerOrganizing
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function ofPlayer(string $playerId): PlayerOrganizing
    {
        if (Uuid::isValid($playerId) === false) {
            return new PlayerOrganizing();
        }

        /** @var list<array{name: null|string, slug: null|string}> $rows a league is a row without a name */
        $rows = $this->database->fetchAllAssociative(<<<'SQL'
WITH own_organization AS (
    SELECT o.id, o.name, o.slug FROM organization o
    WHERE o.added_by_player_id = :playerId
        OR EXISTS (SELECT 1 FROM organization_maintainer om WHERE om.organization_id = o.id AND om.player_id = :playerId)
)
SELECT name, slug FROM own_organization
UNION ALL
SELECT NULL, NULL WHERE EXISTS (
    SELECT 1 FROM league l
    LEFT JOIN competition_series cs ON cs.id = l.series_id
    WHERE l.organization_id IN (SELECT id FROM own_organization)
        OR cs.organization_id IN (SELECT id FROM own_organization)
        OR cs.added_by_player_id = :playerId
        OR EXISTS (SELECT 1 FROM competition_series_maintainer csm WHERE csm.competition_series_id = cs.id AND csm.player_id = :playerId)
)
SQL, ['playerId' => $playerId]);

        $organizations = [];
        $leagues = false;

        foreach ($rows as $row) {
            if ($row['name'] !== null && $row['slug'] !== null) {
                $organizations[] = ['name' => $row['name'], 'slug' => $row['slug']];
            } else {
                $leagues = true;
            }
        }

        usort($organizations, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return new PlayerOrganizing($organizations, $leagues);
    }
}
