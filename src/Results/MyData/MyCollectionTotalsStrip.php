<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\MyData;

/**
 * What My data's totals strip shows (OwnCollectionTotals): the totals, and the sums of the player's own ready-made
 * "Missing pieces" / "Price paid" - null when the player has no such field (then the strip says nothing of it).
 */
readonly final class MyCollectionTotalsStrip
{
    public function __construct(
        public MyCollectionTotals $totals,
        public null|int|float $missingPieces = null,
        public null|int|float $pricePaid = null,
    ) {
    }
}
