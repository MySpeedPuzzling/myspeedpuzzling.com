<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DatePrecision;

/**
 * One solve of a puzzle by a player, alone or in a pair or team (GetSolvesOfPuzzles): when it was, nothing else.
 */
readonly final class SolveOfPuzzle
{
    public function __construct(
        public string $resultId,
        public string $puzzleId,
        // Null = the player gave no date
        public null|DateTimeImmutable $finishedAt,
        public DatePrecision $precision,
        public DateTimeImmutable $trackedAt,
    ) {
    }
}
