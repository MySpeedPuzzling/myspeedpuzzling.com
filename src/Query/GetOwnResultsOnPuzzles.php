<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\OwnResultOnPuzzle;
use SpeedPuzzling\Web\Value\SolvingTimeSource;

/**
 * Whether an official time can be saved without a question (OfficialTimesSavedTogether): every result of the player on
 * these puzzles - alone or in a pair/team, finished or not, of whatever day and event -, the ones that wait to be shown,
 * and the results of single people of the event's imported sheet nobody has claimed.
 *
 * Only the player themselves asks, and the page never says why a time has no box: so a waiting result of somebody they
 * block counts too.
 */
readonly final class GetOwnResultsOnPuzzles
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     * @return array<string, list<OwnResultOnPuzzle>> by puzzle id
     */
    public function of(string $playerId, string $competitionId, array $puzzleIds): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        /** @var list<array{puzzle_id: string, competition_round_id: null|string, seconds_to_solve: null|int|string, pieces_placed: null|int|string, is_shown: bool, is_unclaimed: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT pst.puzzle_id, pst.competition_round_id, pst.seconds_to_solve, pst.pieces_placed, true AS is_shown, false AS is_unclaimed
FROM puzzle_solving_time pst
WHERE pst.player_id = :playerId
    AND pst.puzzle_id IN (:puzzleIds)
UNION ALL
SELECT pst.puzzle_id, pst.competition_round_id, pst.seconds_to_solve, pst.pieces_placed, true, false
FROM puzzling_team_member member
INNER JOIN puzzle_solving_time pst ON pst.puzzling_team_id = member.team_id
WHERE member.player_id = :playerId
    AND pst.player_id IS DISTINCT FROM CAST(:playerId AS UUID)
    AND pst.puzzle_id IN (:puzzleIds)
UNION ALL
SELECT hidden.puzzle_id, NULL, NULL, NULL, false, false
FROM hidden_result hidden
WHERE (hidden.player_id = :playerId OR hidden.member_player_ids @> jsonb_build_array(CAST(:playerId AS text)))
    AND hidden.puzzle_id IN (:puzzleIds)
UNION ALL
SELECT pst.puzzle_id, pst.competition_round_id, pst.seconds_to_solve, pst.pieces_placed, false, true
FROM puzzle_solving_time pst
WHERE pst.competition_id = :competitionId
    AND pst.created_via = :imported
    AND pst.player_id IS NULL
    AND pst.team IS NULL
    AND pst.puzzle_id IN (:puzzleIds)
SQL, [
            'playerId' => $playerId,
            'competitionId' => $competitionId,
            'puzzleIds' => $puzzleIds,
            'imported' => SolvingTimeSource::EventImport->value,
        ], ['puzzleIds' => ArrayParameterType::STRING]);

        $results = [];

        foreach ($rows as $row) {
            $puzzleId = strtolower($row['puzzle_id']);
            $results[$puzzleId][] = new OwnResultOnPuzzle(
                puzzleId: $puzzleId,
                roundId: $row['competition_round_id'] !== null ? strtolower($row['competition_round_id']) : null,
                seconds: $row['seconds_to_solve'] !== null ? (int) $row['seconds_to_solve'] : null,
                piecesPlaced: $row['pieces_placed'] !== null ? (int) $row['pieces_placed'] : null,
                isShown: $row['is_shown'],
                isUnclaimed: $row['is_unclaimed'],
            );
        }

        return $results;
    }
}
