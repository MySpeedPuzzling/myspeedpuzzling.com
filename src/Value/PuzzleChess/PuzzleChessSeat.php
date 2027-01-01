<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\PuzzleChess;

/**
 * One person of a finished game as the phone sent them. Neither an account nor a name: a side nobody was written down for
 */
readonly final class PuzzleChessSeat
{
    public function __construct(
        public null|string $playerId,
        public null|string $name,
    ) {
    }
}
