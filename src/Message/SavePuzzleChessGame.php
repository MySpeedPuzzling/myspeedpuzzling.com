<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\PuzzleChess\FinishedPuzzleChessGame;

readonly final class SavePuzzleChessGame
{
    public function __construct(
        public string $userId,
        public FinishedPuzzleChessGame $game,
    ) {
    }
}
