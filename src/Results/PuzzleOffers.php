<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What the "Offers (2)" line of a puzzle's list behind ⋯ says.
 */
readonly final class PuzzleOffers
{
    public function __construct(
        public string $puzzleName,
        public int $count,
    ) {
    }
}
