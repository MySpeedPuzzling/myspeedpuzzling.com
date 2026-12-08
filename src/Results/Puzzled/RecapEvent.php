<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

use DateTimeImmutable;

/**
 * A publicly visible event the player had results at - `seriesSlug` set for an edition of a series.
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
        public int $solves,
    ) {
    }
}
