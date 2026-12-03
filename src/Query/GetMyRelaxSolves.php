<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\MyRelaxSolve;

/**
 * The viewer's own relax solves (no time) of one puzzle - "My attempts" on the puzzle page lists them next to the timed
 * and unfinished attempts, so a player sees the puzzle was solved relaxed and can open or fix the result. The same
 * rows as the relax count under the leaderboard (GetPuzzleSolvers::untimedCountsByPuzzleId()), narrowed to the viewer:
 * a solo row they own, a pair/team row they are a member of. Their own data - no blocklist or privacy masking needed.
 */
readonly final class GetMyRelaxSolves
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Newest first
     *
     * @return list<MyRelaxSolve>
     */
    public function forPuzzle(string $playerId, string $puzzleId): array
    {
        if (Uuid::isValid($playerId) === false || Uuid::isValid($puzzleId) === false) {
            return [];
        }

        $countsAsSolve = CountsAsSolve::condition('pst');
        $notRelay = IsRelayResult::notRelay('pst');

        $query = <<<SQL
SELECT
    pst.id AS time_id,
    pst.puzzling_type,
    pst.finished_at,
    pst.finished_at_precision,
    pst.tracked_at,
    (pst.created_via IS DISTINCT FROM 'event_import') AS editable
FROM puzzle_solving_time pst
WHERE pst.puzzle_id = :puzzleId
    AND pst.seconds_to_solve IS NULL
    AND {$countsAsSolve}
    AND {$notRelay}
    AND pst.suspicious = false
    AND (
        (pst.puzzling_type = 'solo' AND pst.player_id = :playerId)
        OR (
            pst.puzzling_type IN ('duo', 'team')
            AND pst.team IS NOT NULL
            AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
        )
    )
ORDER BY COALESCE(pst.finished_at, pst.tracked_at) DESC, pst.tracked_at DESC
SQL;

        /**
         * @var list<array{
         *     time_id: string,
         *     puzzling_type: string,
         *     finished_at: null|string,
         *     finished_at_precision: null|string,
         *     tracked_at: string,
         *     editable: bool|int|string,
         * }> $rows
         */
        $rows = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'puzzleId' => $puzzleId])
            ->fetchAllAssociative();

        return array_map(MyRelaxSolve::fromDatabaseRow(...), $rows);
    }
}
