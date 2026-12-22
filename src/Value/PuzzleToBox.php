<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

readonly final class PuzzleToBox
{
    public function __construct(
        public string $puzzleId,
        public string $name,
        public int $piecesCount,
    ) {
    }
}
