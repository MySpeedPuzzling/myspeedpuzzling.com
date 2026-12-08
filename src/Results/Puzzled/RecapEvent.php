<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DatePrecision;

/**
 * A publicly visible event the player had results at - `seriesSlug` set for an edition of a series. `date` is the first
 * result's, known only as exactly as `datePrecision` says: never print a day of a Month or Year date.
 */
readonly final class RecapEvent
{
    public function __construct(
        public string $competitionId,
        public string $name,
        public null|string $slug,
        public null|string $seriesSlug,
        public null|string $countryCode,
        public DateTimeImmutable $date,
        public DatePrecision $datePrecision,
        public int $solves,
    ) {
    }
}
