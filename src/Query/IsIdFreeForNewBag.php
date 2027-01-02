<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * The id of a new bag comes with the form: it may belong to no puzzle yet, or to this very bag when the form is sent twice.
 */
readonly final class IsIdFreeForNewBag
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function check(string $puzzleId, string $name, string $playerId): bool
    {
        $notSecret = PuzzleSecrecy::sqlNotSecret('puzzle');

        return $this->database->fetchOne(<<<SQL
SELECT 1
FROM puzzle
WHERE puzzle.id = :puzzleId
    AND (puzzle.name = :name AND puzzle.added_by_user_id = :playerId AND {$notSecret}) IS NOT TRUE
SQL, [
            'puzzleId' => $puzzleId,
            'name' => $name,
            'playerId' => $playerId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]) === false;
    }
}
