<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueHomePerson;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueHomeTeam;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

/**
 * Who manages a league because of its home (docs/features/leagues/README.md "Permissions") - the inverse of what
 * GetCompetitionPermissions grants there: the series' creator and team, and the creator and team of its organization;
 * or the organization's. After them the league's own managers (LeagueManager), when it has any. Admins are never listed.
 * Organiser pages only (LEAGUE_MANAGE) - a team is not public. Somebody with a private profile is named to whom they allowed
 * and to themselves only (PrivateProfileAccess), else shown by their code. One statement.
 */
readonly final class GetLeagueHomeTeams
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * @return list<LeagueHomeTeam> the league's own home first, then the organization its series belongs to, then the
     *     league's own managers - no such team when it has none
     */
    public function ofLeague(string $leagueId, null|string $viewerPlayerId): array
    {
        if (Uuid::isValid($leagueId) === false) {
            return [];
        }

        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('p');

        /** @var list<array{kind: string, id: string, name: string, player_id: null|string, player_name: null|string, player_code: null|string, creator: null|bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
WITH home AS (
    SELECT l.series_id, COALESCE(l.organization_id, cs.organization_id) AS organization_id
    FROM league l
    LEFT JOIN competition_series cs ON cs.id = l.series_id
    WHERE l.id = :leagueId
), team AS (
    SELECT 'series' AS kind, cs.id, cs.name, people.player_id, people.player_id = cs.added_by_player_id AS creator
    FROM home
    INNER JOIN competition_series cs ON cs.id = home.series_id
    LEFT JOIN LATERAL (
        SELECT cs.added_by_player_id AS player_id WHERE cs.added_by_player_id IS NOT NULL
        UNION
        SELECT csm.player_id FROM competition_series_maintainer csm WHERE csm.competition_series_id = cs.id
    ) people ON true
    UNION ALL
    SELECT 'organization', o.id, o.name, people.player_id, people.player_id = o.added_by_player_id
    FROM home
    INNER JOIN organization o ON o.id = home.organization_id
    LEFT JOIN LATERAL (
        SELECT o.added_by_player_id AS player_id WHERE o.added_by_player_id IS NOT NULL
        UNION
        SELECT om.player_id FROM organization_maintainer om WHERE om.organization_id = o.id
    ) people ON true
    UNION ALL
    SELECT 'league', l.id, l.name, lm.player_id, false
    FROM league_manager lm
    INNER JOIN league l ON l.id = lm.league_id
    WHERE lm.league_id = :leagueId
)
SELECT team.kind, team.id::text AS id, team.name, p.id::text AS player_id, CASE WHEN {$isPrivate} AND p.id::text <> :viewerId THEN NULL ELSE p.name END AS player_name, p.code AS player_code, COALESCE(team.creator, false) AS creator
FROM team
LEFT JOIN player p ON p.id = team.player_id
ORDER BY team.kind DESC, COALESCE(team.creator, false) DESC, player_name, player_code
SQL, ['leagueId' => $leagueId, 'viewerId' => strtolower($viewerPlayerId ?? '')]);

        $people = [];
        $homes = [];

        foreach ($rows as $row) {
            $homes[$row['kind']] = $row;

            if ($row['player_id'] !== null && $row['player_code'] !== null) {
                $people[$row['kind']][] = new LeagueHomePerson($row['player_id'], $row['player_name'], $row['player_code'], $row['creator'] === true);
            }
        }

        return array_values(array_map(
            static fn (array $home): LeagueHomeTeam => new LeagueHomeTeam($home['kind'], $home['id'], $home['name'], $people[$home['kind']] ?? []),
            $homes,
        ));
    }
}
