<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PuzzleChess;

readonly final class PuzzleChessPuzzle
{
    public function __construct(
        public string $puzzleId,
        public string $name,
        public null|string $brandName,
        public int $piecesCount,
        // null while the picture is secret, too
        public null|string $image,
    ) {
    }
}
