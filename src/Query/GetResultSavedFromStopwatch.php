<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeInterface;
use Doctrine\DBAL\Connection;

/**
 * The result a player saved from a stopwatch, for the link on its page. A result does not know its stopwatch: it is their newest one of
 * that puzzle since the clock began. null when they deleted it
 */
readonly final class GetResultSavedFromStopwatch
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function idOf(string $playerId, string $puzzleId, DateTimeInterface $startedAt): null|string
    {
        /** @var false|string $id */
        $id = $this->database->fetchOne(
            'SELECT id FROM puzzle_solving_time WHERE player_id = :playerId AND puzzle_id = :puzzleId AND tracked_at >= :startedAt ORDER BY tracked_at DESC LIMIT 1',
            ['playerId' => $playerId, 'puzzleId' => $puzzleId, 'startedAt' => $startedAt->format('Y-m-d H:i:s')],
        );

        return $id === false ? null : $id;
    }
}
