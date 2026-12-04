<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The names (as the event lists them) of participants a league write reported back - e.g. the people whose second team
 * link SetLeagueDivisions removed - for the organiser's flash. Organiser tooling behind LEAGUE_EDIT; the participant
 * name the organiser typed or imported is theirs to see. One statement, none for no ids.
 */
readonly final class GetLeagueParticipantNames
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $participantIds
     *
     * @return list<string> sorted
     */
    public function byIds(array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<string> $names */
        $names = $this->database->fetchFirstColumn(<<<SQL
SELECT cp.name FROM competition_participant cp WHERE cp.id::text IN (:ids) ORDER BY cp.name
SQL, ['ids' => array_map(strtolower(...), $participantIds)], ['ids' => ArrayParameterType::STRING]);

        return $names;
    }
}
