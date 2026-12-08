<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

readonly final class RecapColourChip
{
    public function __construct(
        public string $family,
        public string $hex,
        public int $stripes,
    ) {
    }
}
