<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One row of the week / month ranking: the puzzle as the list renders it, its distinct players in the window (the row's
 * "N players"; an imported result without a player counts one), its counted results (the tiebreak), the "why" chip, its
 * place in the list as shown (after the read-time guard) and its movement against the previous window.
 */
readonly final class PopularPuzzle
{
    public function __construct(
        public PuzzleOverview $puzzle,
        public int $players,
        public int $results,
        public null|PopularPuzzleChip $chip,
        public int $rank,
        public null|PopularMove $move,
    ) {
    }
}
