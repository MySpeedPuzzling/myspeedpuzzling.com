<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PuzzleChess;

readonly final class PuzzleChessSaveOutcome
{
    public function __construct(
        // The puzzle on the phone is not on the saved game: it is gone, or this player may not know it. One can be chosen later
        public bool $isPuzzleLeftOut,
    ) {
    }
}
