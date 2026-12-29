<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A listing on the marketplace. Marketplace at events (docs/features/marketplace/11-events.md):
 * `bringing` - under the event filter, the seller marked it for the chosen event;
 * `bringingTo` - the nearest marketplace event it is marked for while its seller still goes (everyone sees it);
 * `sellerGoesTo` - the nearest marketplace event both the seller and the viewer go to, not marked for it (only that
 * viewer gets it - "Ask to bring it").
 *
 * An offer of a whole box has `box`, and its name, picture, brand and pieces here are the box's, never those of a hidden
 * puzzle. `puzzleId` is the first puzzle of the offer, which can be the hidden one: for the seller's actions, no page prints it
 * for anybody else.
 */
readonly final class MarketplaceListingItem
{
    public function __construct(
        public string $itemId,
        public string $puzzleId,
        public string $puzzleName,
        public int $piecesCount,
        public null|string $puzzleImage,
        public null|float $puzzleImageRatio,
        public null|string $manufacturerName,
        public string $listingType,
        public null|float $price,
        public string $condition,
        public null|string $comment,
        public bool $reserved,
        public null|string $reservedForPlayerId,
        public null|string $reservedForPlayerName,
        public string $addedAt,
        public string $sellerId,
        public null|string $sellerName,
        public null|string $sellerCode,
        public null|string $sellerAvatar,
        public null|string $sellerCountry,
        // Their profile and player card are closed to the viewer - the listing itself names them
        public bool $sellerIsPrivate,
        public null|string $sellerCurrency,
        public null|string $sellerCustomCurrency,
        public null|string $sellerShippingCost,
        public int $sellerRatingCount = 0,
        public null|float $sellerAverageRating = null,
        public bool $bringing = false,
        public null|MarketplaceEvent $bringingTo = null,
        public null|MarketplaceEvent $sellerGoesTo = null,
        // The puzzle is on the viewer's wishlist (docs/features/wishlist-availability.md)
        public bool $onViewerWishlist = false,
        // How many photos the seller shows on the listing (docs/features/collections/home-collection/README.md "On a listing")
        public int $photoCount = 0,
        public null|OfferedBox $box = null,
        // Somebody without an account the seller wrote down - for the seller's eyes only
        public null|string $reservedForName = null,
    ) {
    }
}
