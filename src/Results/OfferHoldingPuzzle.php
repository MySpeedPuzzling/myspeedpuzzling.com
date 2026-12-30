<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The offer a player has a puzzle in (GetSellSwapListItems::offerOf()): of the puzzle alone, or of a whole box.
 */
readonly final class OfferHoldingPuzzle
{
    public function __construct(
        public string $listingId,
        // Null = the puzzle is offered alone
        public null|string $boxName,
    ) {
    }
}
