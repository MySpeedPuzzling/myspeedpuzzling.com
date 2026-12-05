<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\SiteSearch;

/**
 * A brand the site search found (SearchBrands): its hub link and how many puzzles it shows
 */
readonly final class SiteSearchBrand
{
    public function __construct(
        public string $name,
        public string $slug,
        public null|string $logo,
        public int $puzzlesCount,
    ) {
    }
}
