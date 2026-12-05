<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\SiteSearch;

use SpeedPuzzling\Web\Value\CountryCode;

/**
 * A publicly visible organization the site search found (the organizations directory's row): its page, logo, where it
 * is and how many publicly visible series and one-time events it runs (the directory's counts)
 */
readonly final class SiteSearchOrganizer
{
    public function __construct(
        public string $name,
        public string $slug,
        public null|string $logo,
        public null|CountryCode $countryCode,
        public null|string $region,
        public int $seriesCount,
        public int $eventsCount,
    ) {
    }
}
