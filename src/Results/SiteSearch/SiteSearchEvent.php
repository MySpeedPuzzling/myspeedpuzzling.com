<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\SiteSearch;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * A publicly visible event or series the site search found (SearchEvents): a series, an upcoming event (also one
 * running today or without a date yet) or a past one, whose page holds its results
 */
readonly final class SiteSearchEvent
{
    public function __construct(
        public string $name,
        public string $url,
        public bool $isSeries,
        public bool $isUpcoming,
        public null|DateTimeImmutable $dateFrom,
        public null|DateTimeImmutable $dateTo,
        public null|string $location,
        public null|CountryCode $countryCode,
        public bool $isOnline,
    ) {
    }
}
