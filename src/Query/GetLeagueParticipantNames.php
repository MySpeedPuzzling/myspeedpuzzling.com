<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The names (as the event lists them) of participants a league write reported back - e.g. the people whose second team
 * link SetLeagueDivisions removed - for the organiser's flash. Organiser tooling behind LEAGUE_EDIT; the caller names
 * only people of events the viewer may COMPETITION_EDIT. One statement, none for no ids.
 */
readonly final class GetLeagueParticipantNames
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The names with the event each participant is in, so the caller names only people of events the viewer may edit
     * (LeagueTeamRefusals::names()).
     *
     * @param list<string> $participantIds
     *
     * @return list<array{name: string, competition_id: string}> sorted by name
     */
    public function withEvents(array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<array{name: string, competition_id: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT cp.name, CAST(cp.competition_id AS TEXT) AS competition_id FROM competition_participant cp WHERE cp.id::text IN (:ids) ORDER BY cp.name
SQL, ['ids' => array_map(strtolower(...), $participantIds)], ['ids' => ArrayParameterType::STRING]);

        return $rows;
    }
}
