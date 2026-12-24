<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * Whether a player added at least so many solved puzzles themselves - stops counting there, so a player with thousands
 * costs no more than one with a few
 */
readonly final class CountPlayerSolves
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param int<1, max> $atLeast
     */
    public function hasAtLeast(string $playerId, int $atLeast): bool
    {
        $countsAsSolve = CountsAsSolve::condition('puzzle_solving_time');

        /** @var int|string|false $count */
        $count = $this->database->executeQuery(<<<SQL
SELECT COUNT(*)
FROM (
    SELECT 1
    FROM puzzle_solving_time
    WHERE puzzle_solving_time.player_id = :playerId
        AND puzzle_solving_time.suspicious = false
        AND {$countsAsSolve}
    LIMIT :atLeast
) solves
SQL, ['playerId' => $playerId, 'atLeast' => $atLeast])->fetchOne();

        return (int) $count >= $atLeast;
    }

    /**
     * Whether the player has any result at all, see hasAnotherResult()
     */
    public function hasAnyResult(string $playerId): bool
    {
        return $this->hasResultBesides($playerId, null);
    }

    /**
     * Whether the player has any result besides this one - saved by themselves or by somebody they puzzled with, with a
     * time or without, waiting for verification or not. A row of somebody else's is found by the index on the members.
     */
    public function hasAnotherResult(string $playerId, string $timeId): bool
    {
        return $this->hasResultBesides($playerId, $timeId);
    }

    private function hasResultBesides(string $playerId, null|string $timeId): bool
    {
        return (bool) $this->database->fetchOne(<<<SQL
SELECT EXISTS (
    SELECT 1 FROM puzzle_solving_time WHERE player_id = :playerId AND id IS DISTINCT FROM CAST(:timeId AS UUID)
) OR EXISTS (
    SELECT 1
    FROM puzzle_solving_time
    WHERE team IS NOT NULL
        AND (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
        AND id IS DISTINCT FROM CAST(:timeId AS UUID)
)
SQL, ['playerId' => $playerId, 'timeId' => $timeId]);
    }
}
