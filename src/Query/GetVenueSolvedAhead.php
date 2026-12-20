<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\VenueSolvedAhead;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;

/**
 * Who solved a pair or team round in advance, for the hosts' attendance view only (ONLINE_ROUNDS_MANAGE): why a pair waits for
 * their word though its names are clear (docs/features/online-competitions/venue-parts.md §9). Whoever typed the names never
 * gets any of it. The same runs as OnlineAdvanceRun::keepsOutOfTheLiveRound().
 */
readonly final class GetVenueSolvedAhead
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $roundIds
     */
    public function ofRounds(array $roundIds): VenueSolvedAhead
    {
        if ($roundIds === []) {
            return new VenueSolvedAhead([]);
        }

        $dropped = OnlineAdvanceRunStatus::Dropped->value;
        /** @var list<array{round_id: string, participant_id: string, in_team: bool, alone: bool, together: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH solved AS (
    SELECT DISTINCT entry.entry_id AS row_id
    FROM online_advance_run run
    INNER JOIN online_entry entry ON entry.id = run.online_entry_id
    INNER JOIN competition_participant_round held ON held.id = entry.entry_id
    WHERE held.round_id IN (:rounds) AND run.started_at_ms IS NOT NULL AND run.status <> '{$dropped}'
)
SELECT place.round_id, place.participant_id, place.team_id IS NOT NULL AS in_team,
    place.id IN (SELECT row_id FROM solved) AS alone,
    COALESCE(team.online_captain_round_id IN (SELECT row_id FROM solved), false) AS together
FROM competition_participant_round place
LEFT JOIN competition_team team ON team.id = place.team_id
WHERE place.round_id IN (:rounds) AND EXISTS (SELECT 1 FROM solved)
SQL,
            ['rounds' => $roundIds],
            ['rounds' => ArrayParameterType::STRING],
        );
        $places = [];

        foreach ($rows as $row) {
            $places[strtolower($row['round_id'])][strtolower($row['participant_id'])] = ['inTeam' => $row['in_team'], 'alone' => $row['alone'], 'together' => $row['together']];
        }

        return new VenueSolvedAhead($places);
    }
}
