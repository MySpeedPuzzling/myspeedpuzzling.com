<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\HowPuzzleLeft;

/**
 * One listing sold, swapped or given away. Answers a SaleAtHome (what the sale did to the seller's collections).
 */
readonly final class MarkPuzzleAsSoldOrSwapped
{
    /**
     * @param bool $keepInCollection the sold dialog's "Also remove it from my collection" switched off - read only when
     *        the seller owns exactly one copy; of a whole box it is about all its puzzles (docs/features/collections/home-collection/README.md "Selling and swapping")
     * @param null|HowPuzzleLeft $howForBoth what a "Sell or swap" listing became (the dialog asks); null = sold
     * @param null|string $soldListId the member's collection of type "Sold or given away" the puzzle is noted in, null = none
     */
    public function __construct(
        public string $sellSwapListItemId,
        public string $playerId,
        public null|string $buyerInput,
        public bool $keepInCollection = false,
        public null|HowPuzzleLeft $howForBoth = null,
        public null|string $soldListId = null,
    ) {
    }
}
