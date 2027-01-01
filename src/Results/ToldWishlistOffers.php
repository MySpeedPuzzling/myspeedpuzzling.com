<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\ListingType;

/**
 * What a line "from your wishlist" is about now: the offers that are still there for the reader, the newest one by name
 */
readonly final class ToldWishlistOffers
{
    public function __construct(
        /** @var positive-int */
        public int $count,
        // Of a whole box the name of the box
        public string $name,
        public string $puzzleId,
        public ListingType $listingType,
    ) {
    }

    /** `quiet_notice.wishlist_offers.line.*` */
    public function words(): string
    {
        return $this->count > 1 ? 'several' : $this->listingType->value;
    }
}
