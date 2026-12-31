<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeZone;

readonly final class WishlistOfferToTell
{
    public function __construct(
        public string $listingId,
        public string $puzzleId,
        public string $sellerId,
        // Whose day it is: the reader's
        public DateTimeZone $zone,
    ) {
    }
}
