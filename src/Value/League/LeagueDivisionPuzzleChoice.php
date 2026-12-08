<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * One choice of SetLeagueDivisionPuzzles: show (true) or do not show (false) the puzzle under the division's "Puzzles
 * this season", or null = back to automatic (LeagueDivisionPuzzles decides from the nights and the results).
 */
readonly final class LeagueDivisionPuzzleChoice
{
    public function __construct(
        public string $divisionId,
        public string $puzzleId,
        public null|bool $shown,
    ) {
    }
}
