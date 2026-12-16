<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What was true about a solo solve when it was added (Query\GetRecapGoodNewsFacts) - raw numbers, RecapGoodNewsPicker
 * decides which one is worth saying. Times in seconds.
 */
final readonly class RecapGoodNewsFacts
{
    public function __construct(
        // Waiting for verification: nothing about its speed is said
        public bool $suspicious,
        public bool $firstTry,
        // The player's earlier solo times on this puzzle
        public null|int $previousBest = null,
        public null|int $previousLast = null,
        public null|int $previousFirst = null,
        // ... and at this piece count
        public null|int $previousBestAtSize = null,
        public int $resultsAtSize = 0,
        // The median of the last 12 months, and of the 12 months before - null under MINIMUM_FOR_USUAL results
        public null|int $usualAtSize = null,
        public null|int $usualAtSizeYearEarlier = null,
        // First tries of other ranked players on this puzzle
        public int $othersFirstTries = 0,
        public int $othersSlower = 0,
        // Pairs, teams and players who finished the puzzle before, this player's own results left out
        public int $finishersBefore = 0,
        // This solve included, pairs and teams too
        public int $nthResult = 0,
        public int $nthThisMonth = 0,
        // The last one was unboxed (said only of an unboxed solve)
        public bool $previousLastUnboxed = false,
    ) {
    }
}
