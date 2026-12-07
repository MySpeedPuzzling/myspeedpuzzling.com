<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\MyData;

/**
 * What My data's totals strip shows (OwnCollectionTotals): the totals, the puzzles whose ready-made "Missing pieces"
 * is above 0 and the sum of "Price paid" - null when the player has no such field (then the strip says nothing of it).
 */
readonly final class MyCollectionTotalsStrip
{
    public function __construct(
        public MyCollectionTotals $totals,
        public null|int $withMissingPieces = null,
        public null|int|float $pricePaid = null,
    ) {
    }
}
