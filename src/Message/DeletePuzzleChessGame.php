<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * For everybody who played it, by whoever kept it. A result made of it stays
 */
readonly final class DeletePuzzleChessGame
{
    public function __construct(
        public UuidInterface $gameId,
        public string $userId,
    ) {
    }
}
