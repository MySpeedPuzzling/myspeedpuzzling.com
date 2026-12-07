<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One row of the week / month ranking: the puzzle as the list renders it, its distinct players in the window (the row's
 * "N players"; an imported result without a player counts one), its counted results (the tiebreak) and the "why" chip.
 */
readonly final class PopularPuzzle
{
    public function __construct(
        public PuzzleOverview $puzzle,
        public int $players,
        public int $results,
        public null|PopularPuzzleChip $chip,
    ) {
    }
}
