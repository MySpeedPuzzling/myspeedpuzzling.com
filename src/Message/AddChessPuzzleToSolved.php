<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * "Add the puzzle to our solved ones": a result without a time for all who played, once per game
 */
readonly final class AddChessPuzzleToSolved
{
    public function __construct(
        public UuidInterface $gameId,
        public string $userId,
    ) {
    }
}
