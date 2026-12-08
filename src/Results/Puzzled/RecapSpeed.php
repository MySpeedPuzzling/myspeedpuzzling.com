<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DatePrecision;

/**
 * The fastest solo time of the year at `pieces` pieces, compared only with the player's own earlier best. `date` is
 * known only as exactly as `datePrecision` says: never print a day of a Month or Year date.
 */
readonly final class RecapSpeed
{
    public function __construct(
        public RecapPuzzle $puzzle,
        public int $pieces,
        public int $seconds,
        public DateTimeImmutable $date,
        public DatePrecision $datePrecision,
        public null|int $previousBestSeconds,
        public bool $isNewBest,
    ) {
    }
}
