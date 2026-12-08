<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

use DateTimeImmutable;

/**
 * The fastest solo time of the year at `pieces` pieces, compared only with the player's own earlier best.
 */
readonly final class RecapSpeed
{
    public function __construct(
        public RecapPuzzle $puzzle,
        public int $pieces,
        public int $seconds,
        public DateTimeImmutable $date,
        public null|int $previousBestSeconds,
        public bool $isNewBest,
    ) {
    }
}
