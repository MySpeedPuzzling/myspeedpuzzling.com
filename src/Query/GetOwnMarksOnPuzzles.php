<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\OwnPuzzleMarks;
use SpeedPuzzling\Web\Value\WishedPuzzle;

/**
 * The tick and the heart of a few puzzles: which of them the signed-in player solved (also in a pair, a team or without a
 * time) and which they wish for. The same two rules as GetUserPuzzleStatuses, which reads everything a player has - too
 * much for a list that is asked again with every typed letter (the site search, docs/features/site-search.md).
 *
 * One statement: the player's own results are looked up per puzzle asked for, their pair and team results and their wishes
 * are read once (a condition with OR over both halves read the team results again for every puzzle). The player's own
 * data - called for the signed-in player.
 */
readonly final class GetOwnMarksOnPuzzles
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     */
    public function ofPlayer(string $playerId, array $puzzleIds): OwnPuzzleMarks
    {
        $puzzleIds = array_values(array_unique(array_filter($puzzleIds, Uuid::isValid(...))));

        if ($puzzleIds === [] || Uuid::isValid($playerId) === false) {
            return OwnPuzzleMarks::none();
        }

        $countsAsSolve = CountsAsSolve::condition('pst');
        $wished = WishedPuzzle::condition('CAST(:playerId AS UUID)', 'asked.id');

        $query = <<<SQL
SELECT
    asked.id,
    (
        EXISTS (
            SELECT 1
            FROM puzzle_solving_time pst
            WHERE pst.puzzle_id = asked.id
                AND pst.player_id = CAST(:playerId AS UUID)
                AND {$countsAsSolve}
        )
        OR asked.id IN (
            SELECT pst.puzzle_id
            FROM puzzle_solving_time pst
            WHERE pst.team IS NOT NULL
                AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
                AND {$countsAsSolve}
        )
    ) AS solved,
    {$wished} AS wished
FROM unnest(CAST(:puzzleIds AS UUID[])) AS asked (id)
SQL;

        /** @var list<array{id: string, solved: bool, wished: bool}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'puzzleIds' => '{' . implode(',', $puzzleIds) . '}'])
            ->fetchAllAssociative();

        return new OwnPuzzleMarks(
            solved: array_column(array_filter($rows, static fn (array $row): bool => $row['solved']), 'id'),
            wished: array_column(array_filter($rows, static fn (array $row): bool => $row['wished']), 'id'),
        );
    }
}
