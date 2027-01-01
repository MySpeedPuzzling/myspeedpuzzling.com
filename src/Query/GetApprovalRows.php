<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ApprovalRows;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;

/**
 * The rows an organiser's yes to a link request writes (Services\ParticipantsSheet\Undo\ApprovalUndo), read under the
 * event's lock before it, after it, and when it is taken back.
 */
readonly final class GetApprovalRows
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param non-empty-list<string> $participantIds the name first, then the rows of the player it lets go of
     */
    public function of(string $competitionId, array $participantIds, string $playerId): ApprovalRows
    {
        $parameters = ['competitionId' => $competitionId, 'participantIds' => $participantIds];
        $types = ['participantIds' => ArrayParameterType::STRING];
        $going = CompetitionParticipantGoing::sql('cp');
        $entryHasResult = OfficialResultsGuard::sqlEntryHoldsOfficialData('cpr');
        $teamHasResult = OfficialResultsGuard::sqlEntryHoldsOfficialData('ct');
        $freeTeamPlaces = TeamPlaces::sqlFree('c.id');
        $takenInRound = TeamPlaces::sqlTakenIn('cr', <<<SQL
(
    SELECT COUNT(*)
    FROM competition_participant_round cpr
    INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
    WHERE cpr.round_id = cr.id AND {$going}
)
SQL);

        return new ApprovalRows(
            people: $this->rows(
                <<<SQL
SELECT cp.id, cp.player_id, cp.connected_at, cp.connected_via, cp.online_link_confirmed_at, cp.privacy_ticked_at, cp.deleted_at,
    cp.registration_status, cp.registered_at, cp.paid_at, cp.checked_in_at
FROM competition_participant cp
WHERE cp.competition_id = :competitionId AND cp.id IN (:participantIds)
SQL,
                $parameters,
                $types,
            ),
            entries: $this->rows(
                <<<SQL
SELECT cpr.id, cpr.participant_id, cpr.round_id, cpr.team_id, cpr.division_id, cpr.table_number,
    ({$entryHasResult} OR COALESCE({$teamHasResult}, false) OR EXISTS (SELECT 1 FROM online_entry oe WHERE oe.entry_id = cpr.id)) AS is_recorded
FROM competition_participant_round cpr
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
LEFT JOIN competition_team ct ON ct.id = cpr.team_id
WHERE cp.competition_id = :competitionId AND cp.id IN (:participantIds)
SQL,
                $parameters,
                $types,
            ),
            registrations: $this->rows(
                <<<SQL
SELECT crr.id, crr.participant_id, crr.round_id, crr.division_id, crr.registered_at, crr.waiting_since, crr.paid_at, crr.checked_in_at
FROM competition_round_registration crr
INNER JOIN competition_participant cp ON cp.id = crr.participant_id
WHERE cp.competition_id = :competitionId AND cp.id IN (:participantIds)
SQL,
                $parameters,
                $types,
            ),
            requests: $this->rows(
                <<<SQL
SELECT plr.id, plr.player_id, plr.status
FROM participant_link_request plr
WHERE plr.competition_id = :competitionId AND (plr.participant_id = :participantId OR plr.player_id = :playerId)
SQL,
                ['competitionId' => $competitionId, 'participantId' => $participantIds[0], 'playerId' => $playerId],
            ),
            spots: $this->rows(
                <<<SQL
SELECT cr.id, cr.registration_capacity AS capacity, {$takenInRound} AS taken
FROM competition_round cr
INNER JOIN competition c ON c.id = cr.competition_id
WHERE cr.competition_id = :competitionId AND c.registration_managed AND c.registration_by_round
UNION ALL
SELECT c.id, c.capacity AS capacity, (
    SELECT COUNT(*) FROM competition_participant cp WHERE cp.competition_id = c.id AND {$going}
) + {$freeTeamPlaces} AS taken
FROM competition c
WHERE c.id = :competitionId AND c.registration_managed
SQL,
                ['competitionId' => $competitionId],
            ),
            teams: $this->rows(
                <<<SQL
SELECT ctr.id, ctr.captain_id, ctr.team_id, ctr.paid_at
FROM competition_team_registration ctr
WHERE ctr.captain_id IN (:participantIds)
    OR ctr.team_id IN (SELECT theirs.team_id FROM competition_participant_round theirs WHERE theirs.participant_id IN (:participantIds))
SQL,
                ['participantIds' => $participantIds],
                $types,
            ),
        );
    }

    /**
     * @param array<string, string|list<string>> $parameters
     * @param array<string, ArrayParameterType> $types
     *
     * @return array<string, array<string, null|string|int|bool>> id => the other columns
     */
    private function rows(string $sql, array $parameters, array $types = []): array
    {
        /** @var list<array<string, null|string|int|bool>> $fetched */
        $fetched = $this->database->fetchAllAssociative($sql, $parameters, $types);
        $rows = [];

        foreach ($fetched as $row) {
            $id = (string) $row['id'];
            unset($row['id']);
            // In a fixed order: compared with the rows a receipt kept
            ksort($row);
            $rows[$id] = $row;
        }

        ksort($rows);

        return $rows;
    }
}
