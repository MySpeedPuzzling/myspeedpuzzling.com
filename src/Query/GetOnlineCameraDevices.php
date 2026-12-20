<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The device that holds the camera of each person's online entry (OnlineEntry::$activeDeviceId), round by round - of a pair
 * or team the entry every member's link opens (OnlineEntryHolder). One statement, however many people and rounds.
 */
readonly final class GetOnlineCameraDevices
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $participantIds
     * @param list<string> $roundIds
     * @return array<string, array<string, string>> participant id => round id => device id; only where a device holds it
     */
    public function ofPeople(array $participantIds, array $roundIds): array
    {
        if ($participantIds === [] || $roundIds === []) {
            return [];
        }

        $query = <<<SQL
SELECT
    member_round.participant_id,
    member_round.round_id,
    online_entry.active_device_id
FROM competition_participant_round member_round
INNER JOIN competition_round round ON round.id = member_round.round_id
LEFT JOIN competition_team team ON team.id = member_round.team_id
INNER JOIN online_entry ON online_entry.entry_id = CASE
    WHEN round.category = 'solo' THEN member_round.id
    ELSE COALESCE(team.online_captain_round_id, member_round.id)
END
WHERE member_round.participant_id IN (:participants)
    AND member_round.round_id IN (:rounds)
    AND online_entry.active_device_id IS NOT NULL
SQL;

        /** @var list<array{participant_id: string, round_id: string, active_device_id: string}> $rows */
        $rows = $this->database
            ->executeQuery(
                $query,
                ['participants' => $participantIds, 'rounds' => $roundIds],
                ['participants' => ArrayParameterType::STRING, 'rounds' => ArrayParameterType::STRING],
            )
            ->fetchAllAssociative();
        $devices = [];

        foreach ($rows as $row) {
            $devices[strtolower($row['participant_id'])][strtolower($row['round_id'])] = $row['active_device_id'];
        }

        return $devices;
    }
}
