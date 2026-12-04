<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\PuzzleMergeOverlapTime;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\DatePrecision;

/**
 * The people with results on more than one of the puzzles of a merge request - the merge review shows what the merge
 * will do with them (docs/features/puzzle-approvals.md "Who has results on more than one").
 *
 * A person is a solo result's player or a registered member of a pair/team result, like the duplicate detection
 * (GetDuplicateCandidates) and the first-try rules (GetFirstTryTimes); guests and tracker-less solo results (event
 * imports) are nobody. Every result counts, suspicious and unfinished ones too - a merge moves them all.
 * Moderation tooling: the blocklist does not apply, a private player is masked unless revealed to the reviewer.
 */
readonly final class GetPuzzleMergeOverlap
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     * @return list<array{playerId: string, name: null|string, code: string, masked: bool, time: PuzzleMergeOverlapTime}>
     *     by person, then by when each result was solved
     */
    public function ofPuzzles(array $puzzleIds): array
    {
        if (count($puzzleIds) < 2) {
            return [];
        }

        $period = DatePrecision::sqlSolvedPeriod('pst');
        $finished = CountsAsSolve::condition('pst');

        $query = <<<SQL
WITH person_result AS (
    SELECT pst.id, pst.player_id AS person_id, pst.puzzle_id
    FROM puzzle_solving_time pst
    WHERE pst.puzzle_id IN (:puzzleIds)
        AND pst.puzzling_team_id IS NULL
        AND pst.player_id IS NOT NULL
    UNION ALL
    SELECT pst.id, member.player_id, pst.puzzle_id
    FROM puzzle_solving_time pst
    INNER JOIN puzzling_team_member member ON member.team_id = pst.puzzling_team_id AND member.player_id IS NOT NULL
    WHERE pst.puzzle_id IN (:puzzleIds)
),
overlapping AS (
    SELECT person_id
    FROM person_result
    GROUP BY person_id
    HAVING COUNT(DISTINCT puzzle_id) > 1
)
SELECT
    person.id AS player_id,
    person.name,
    person.code,
    {$this->privateProfileAccess->sqlIsPrivate('person')} AS masked,
    pst.id AS time_id,
    pst.puzzle_id,
    pst.seconds_to_solve,
    {$finished} AS finished,
    {$period} AS solved_day,
    pst.first_attempt,
    CASE WHEN pst.puzzling_team_id IS NULL THEN 1 ELSE (
        SELECT COUNT(*) FROM puzzling_team_member size WHERE size.team_id = pst.puzzling_team_id
    ) END AS group_size,
    pst.suspicious
FROM person_result
INNER JOIN overlapping ON overlapping.person_id = person_result.person_id
INNER JOIN puzzle_solving_time pst ON pst.id = person_result.id
INNER JOIN player person ON person.id = person_result.person_id
ORDER BY person.name NULLS LAST, person.code, person.id, COALESCE(pst.finished_at, pst.tracked_at), pst.id
SQL;

        /** @var list<array{player_id: string, name: null|string, code: string, masked: bool, time_id: string, puzzle_id: string, seconds_to_solve: null|int|string, finished: bool, solved_day: string, first_attempt: bool, group_size: int|string, suspicious: bool}> $rows */
        $rows = $this->database->fetchAllAssociative($query, ['puzzleIds' => $puzzleIds], [
            'puzzleIds' => ArrayParameterType::STRING,
        ]);

        return array_map(static fn (array $row): array => [
            'playerId' => $row['player_id'],
            'name' => $row['name'],
            'code' => $row['code'],
            'masked' => (bool) $row['masked'],
            'time' => new PuzzleMergeOverlapTime(
                timeId: $row['time_id'],
                puzzleId: $row['puzzle_id'],
                secondsToSolve: $row['seconds_to_solve'] !== null ? (int) $row['seconds_to_solve'] : null,
                finished: (bool) $row['finished'],
                solvedDay: $row['solved_day'],
                firstAttempt: (bool) $row['first_attempt'],
                groupSize: (int) $row['group_size'],
                suspicious: (bool) $row['suspicious'],
            ),
        ], $rows);
    }
}
