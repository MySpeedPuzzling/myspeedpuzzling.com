<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\MyData;

/**
 * What the player's results hold before any filter: how many there are, and which filters could take any of them away
 * (docs/features/my-data.md).
 */
readonly final class MyDataResultFacts
{
    public function __construct(
        public int $total = 0,
        public null|int $oldestYear = null,
        // How many of solo, pair and team there are
        public int $solvingTypes = 0,
        public bool $hasFirstTries = false,
        public bool $hasImported = false,
        public bool $hasComments = false,
        public bool $hasPhotos = false,
    ) {
    }
}
