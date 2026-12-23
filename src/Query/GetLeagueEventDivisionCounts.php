<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueEventDivisionsCount;

/**
 * The events a league's nights belong to, each with how many divisions it has of its own - the way from the league's
 * Divisions page to each event's. Organiser tooling behind LEAGUE_EDIT, drafts included: the caller names and links only
 * the events the viewer may COMPETITION_EDIT. One statement.
 */
readonly final class GetLeagueEventDivisionCounts
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<LeagueEventDivisionsCount> by the event's first night in the league
     */
    public function ofLeague(string $leagueId): array
    {
        /** @var list<array{id: string, name: string, divisions: int}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT c.id::text AS id, c.name, (SELECT COUNT(*) FROM competition_division cd WHERE cd.competition_id = c.id) AS divisions
FROM league_week lw
INNER JOIN league_week_round lwr ON lwr.week_id = lw.id
INNER JOIN competition_round cr ON cr.id = lwr.round_id
INNER JOIN competition c ON c.id = cr.competition_id
WHERE lw.league_id = :leagueId
GROUP BY c.id, c.name
ORDER BY MIN(cr.starts_at), c.name, c.id
SQL, ['leagueId' => $leagueId]);

        return array_map(static fn (array $row): LeagueEventDivisionsCount => new LeagueEventDivisionsCount($row['id'], $row['name'], $row['divisions']), $rows);
    }
}
