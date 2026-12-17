<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A puzzle the player wishes for, as the ask-to-borrow sheet names it (GetWishedPuzzles)
 */
final readonly class WishedPuzzleOverview
{
    public function __construct(
        public string $puzzleId,
        public string $puzzleName,
        public int $piecesCount,
    ) {
    }
}
