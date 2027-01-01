<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * "Remove from my games" of somebody who did not keep it: the others still have the game
 */
readonly final class LeavePuzzleChessGame
{
    public function __construct(
        public UuidInterface $gameId,
        public string $userId,
    ) {
    }
}
