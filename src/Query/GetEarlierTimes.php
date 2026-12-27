<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\EarlierTimes;
use SpeedPuzzling\Web\Results\RecentActivityItem;
use SpeedPuzzling\Web\Value\PiecesRange;

/**
 * The times that one result of a player can be compared with: solved before it by the same people, alone or as the same
 * pair or team, at the same size (a class of piece counts) - and among them the first and the last on the same puzzle. A
 * boxed time and an unboxed one are not compared on a puzzle; that first or last time is then not there.
 */
readonly final class GetEarlierTimes
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function thanResult(string $playerId, RecentActivityItem $result): EarlierTimes
    {
        // The viewer's own history, their pairs and teams too: nobody is hidden from it
        $samePeople = $result->players === null
            ? "earlier.player_id = :people AND earlier.puzzling_type = 'solo'"
            : 'earlier.puzzling_team_id = :people';

        /** @var array{first: null|int, last: null|int, fastest: null|int, times: int} $row */
        $row = $this->database->fetchAssociative(<<<SQL
SELECT
    (ARRAY_AGG(CASE WHEN earlier.unboxed = :unboxed THEN earlier.seconds_to_solve END ORDER BY COALESCE(earlier.finished_at, earlier.tracked_at), earlier.tracked_at) FILTER (WHERE earlier.puzzle_id = :puzzleId))[1] AS first,
    (ARRAY_AGG(CASE WHEN earlier.unboxed = :unboxed THEN earlier.seconds_to_solve END ORDER BY COALESCE(earlier.finished_at, earlier.tracked_at) DESC, earlier.tracked_at DESC) FILTER (WHERE earlier.puzzle_id = :puzzleId))[1] AS last,
    MIN(earlier.seconds_to_solve) AS fastest,
    COUNT(*) AS times
FROM puzzle_solving_time earlier
INNER JOIN puzzle ON puzzle.id = earlier.puzzle_id
WHERE {$samePeople}
    AND earlier.id <> :resultId
    AND earlier.suspicious = false
    AND earlier.seconds_to_solve IS NOT NULL
    AND puzzle.pieces_count BETWEEN :piecesMin AND :piecesMax
    AND (COALESCE(earlier.finished_at, earlier.tracked_at), earlier.tracked_at) < (CAST(:solvedAt AS TIMESTAMP), CAST(:savedAt AS TIMESTAMP))
SQL, [
            'people' => $result->players === null ? $playerId : $result->teamId,
            'resultId' => $result->id,
            'puzzleId' => $result->puzzleId,
            'unboxed' => $result->unboxed,
            'solvedAt' => ($result->finishedAt ?? $result->trackedAt)->format('Y-m-d H:i:s'),
            'savedAt' => $result->trackedAt->format('Y-m-d H:i:s'),
            ...PiecesRange::classParameters(PiecesRange::classOf($result->piecesCount)),
        ], ['unboxed' => 'boolean']);

        return new EarlierTimes($row['first'], $row['last'], $row['fastest'], $row['times']);
    }
}
