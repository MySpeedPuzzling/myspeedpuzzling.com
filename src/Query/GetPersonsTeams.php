<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\PersonsTeam;
use SpeedPuzzling\Web\Value\GeneratedRoundName;

/**
 * The pairs and teams one person is in at an event, for their own "Your registration" and the page of their personal link.
 * The others by the name the event's public pages show (GetPublicParticipantNames), nothing of a profile - so there is nothing
 * of a private player to mask. One's own pair or team is whole, also with somebody they blocked - the rule of finished results (HiddenPlayers::sqlExcludeTeam()):
 * they will sit at that table. Nobody else reads it.
 */
readonly final class GetPersonsTeams
{
    public function __construct(
        private Connection $database,
        private GetPublicParticipantNames $getPublicParticipantNames,
    ) {
    }

    /**
     * @return array<string, PersonsTeam> round id => theirs, by the rounds' start; one without a name and without anybody else says nothing and is left out
     */
    public function ofPlayer(string $competitionId, string $playerId): array
    {
        return $this->ofPerson($competitionId, 'participant.player_id', $playerId);
    }

    /**
     * Without an account, for whoever holds the personal link
     *
     * @return array<string, PersonsTeam> as above
     */
    public function ofParticipant(string $competitionId, string $participantId): array
    {
        return $this->ofPerson($competitionId, 'participant.id', $participantId);
    }

    /**
     * @param 'participant.id'|'participant.player_id' $column
     *
     * @return array<string, PersonsTeam>
     */
    private function ofPerson(string $competitionId, string $column, string $personId): array
    {
        $query = <<<SQL
SELECT event.participant_names,
    round.id AS round_id,
    round.name AS round_name,
    round.generated_name,
    team.id AS team_id,
    team.name,
    COALESCE(json_agg(person.name ORDER BY person.name, person.id) FILTER (WHERE person.id IS NOT NULL), '[]') AS mates
FROM competition_participant participant
INNER JOIN competition event ON event.id = participant.competition_id
INNER JOIN competition_participant_round own ON own.participant_id = participant.id
INNER JOIN competition_team team ON team.id = own.team_id
INNER JOIN competition_round round ON round.id = own.round_id
LEFT JOIN competition_participant_round mate ON mate.team_id = own.team_id AND mate.id <> own.id
LEFT JOIN competition_participant person ON person.id = mate.participant_id AND person.deleted_at IS NULL
WHERE participant.competition_id = :competitionId
    AND {$column} = :personId
    AND participant.deleted_at IS NULL
GROUP BY event.id, own.id, team.id, round.id
HAVING team.name IS NOT NULL OR COUNT(person.id) > 0
ORDER BY round.starts_at, round.id
SQL;

        /** @var list<array{participant_names: null|string, round_id: string, round_name: string, generated_name: null|string, team_id: string, name: null|string, mates: string}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['competitionId' => $competitionId, 'personId' => $personId])
            ->fetchAllAssociative();
        $teams = [];

        foreach ($rows as $row) {
            $names = $this->getPublicParticipantNames->forEvent($competitionId, $row['participant_names']);
            /** @var list<string> $mates */
            $mates = json_decode($row['mates'], true, flags: JSON_THROW_ON_ERROR);
            $teams[$row['round_id']] = new PersonsTeam(
                $row['team_id'],
                $row['round_name'],
                GeneratedRoundName::fromJson($row['generated_name']),
                $names->teamName($row['name']),
                $row['name'] ?? '',
                array_map($names->name(...), $mates),
            );
        }

        return $teams;
    }
}
