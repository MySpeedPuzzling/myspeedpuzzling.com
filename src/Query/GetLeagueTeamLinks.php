<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueTeamLink;

/**
 * The stored participant links of a league (league_entrant_link) for its organiser's teams page: who is linked to which
 * team (or refused - "Not this team"), with the event the participant is in. Organiser tooling behind LEAGUE_EDIT - the
 * names are the event's participant names; removed participants left out. One statement. The caller masks the links of
 * events the viewer may not COMPETITION_EDIT (LeagueTeamLink::masked() - LeagueTeamsOverview). The links derived on
 * every read (same ticket, same player) are LeagueTeamsOverview's, not listed here.
 */
readonly final class GetLeagueTeamLinks
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<LeagueTeamLink> by team, then name
     */
    public function ofLeague(string $leagueId): array
    {
        /** @var list<array{entrant_id: string, participant_id: string, participant_name: string, competition_id: string, competition_name: string, kind: string, substitute: bool, via: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    lel.entrant_id::text AS entrant_id,
    cp.id::text AS participant_id,
    cp.name AS participant_name,
    c.id::text AS competition_id,
    c.name AS competition_name,
    lel.kind,
    lel.substitute,
    lel.via
FROM league_entrant_link lel
INNER JOIN competition_participant cp ON cp.id = lel.participant_id AND cp.deleted_at IS NULL
INNER JOIN competition c ON c.id = cp.competition_id
WHERE lel.league_id = :leagueId
ORDER BY lel.entrant_id, cp.name, cp.id
SQL, ['leagueId' => $leagueId]);

        return array_map(static fn (array $row): LeagueTeamLink => new LeagueTeamLink(
            entrantId: $row['entrant_id'],
            participantId: $row['participant_id'],
            participantName: $row['participant_name'],
            competitionName: $row['competition_name'],
            refused: $row['kind'] === 'refused',
            substitute: $row['substitute'],
            via: $row['via'],
            competitionId: strtolower($row['competition_id']),
        ), $rows);
    }
}
