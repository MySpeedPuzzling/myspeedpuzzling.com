<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The best time of the same people on a puzzle, in a row that shows another attempt of theirs. The place is everybody's
 * board's: solo only.
 */
readonly final class BestTimeOfPuzzle
{
    public function __construct(
        public int $seconds,
        public null|PlayerRanking $place,
    ) {
    }
}
