<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

readonly final class RecapColours
{
    /**
     * @param list<string> $stripes one `#rrggbb` per solve that has a colour analysis, in date order
     * @param array<string, float> $families colour family => share 0..1 of the analysed solves, largest first
     * @param list<RecapColourChip> $chips
     */
    public function __construct(
        public array $stripes,
        public array $families,
        public array $chips,
    ) {
    }
}
