<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * Which puzzle a kept game of puzzle chess was played with: the page of the game itself does not ask
 */
readonly final class ChooseChessPuzzle
{
    public function __construct(
        public UuidInterface $gameId,
        public string $userId,
        public string $puzzleId,
    ) {
    }
}
