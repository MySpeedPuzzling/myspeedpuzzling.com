<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * The names of the pairs and teams an event's participants are in - at the door people say the name of their pair.
 */
readonly final class GetParticipantTeamNames
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array<string, list<string>> participant id => the names, each once, the latest round's first
     */
    public function ofCompetition(string $competitionId): array
    {
        $query = <<<SQL
SELECT cpr.participant_id, ct.name
FROM competition_participant_round cpr
INNER JOIN competition_team ct ON ct.id = cpr.team_id
INNER JOIN competition_round cr ON cr.id = cpr.round_id
WHERE cr.competition_id = :competitionId
    AND ct.name IS NOT NULL
GROUP BY cpr.participant_id, ct.name
ORDER BY MAX(cr.starts_at) DESC, ct.name
SQL;

        /** @var list<array{participant_id: string, name: string}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['competitionId' => $competitionId])
            ->fetchAllAssociative();

        $names = [];

        foreach ($rows as $row) {
            $names[$row['participant_id']][] = $row['name'];
        }

        return $names;
    }
}
