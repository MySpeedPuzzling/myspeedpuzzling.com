<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use SpeedPuzzling\Web\Value\PuzzleNames;

/**
 * An offer on a seller's list. Of a whole box: `box`, and what else is told of a puzzle here as in MarketplaceListingItem.
 */
readonly final class SellSwapListItemOverview
{
    /**
     * @param list<string> $photoPaths public keys of the photos the seller shows on the listing, in their order
     *        (sell_swap_list_item_photo - docs/features/collections/home-collection/README.md "On a listing")
     */
    public function __construct(
        public string $sellSwapListItemId,
        public string $puzzleId,
        public string $puzzleName,
        public PuzzleNames $puzzleAlternativeNames,
        // The stored search keys - every name, every code, folded - that the list's search filter reads
        public null|string $searchNames,
        public null|string $searchCodes,
        public int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        public null|float $imageRatio,
        public ListingType $listingType,
        public null|float $price,
        public PuzzleCondition $condition,
        public null|string $comment,
        public DateTimeImmutable $addedAt,
        public bool $reserved,
        public null|string $reservedForPlayerId,
        public null|string $reservedForPlayerName,
        public bool $publishedOnMarketplace = true,
        public array $photoPaths = [],
        public null|OfferedBox $box = null,
        // Somebody without an account the seller wrote down - for the seller's eyes only
        public null|string $reservedForName = null,
    ) {
    }
}
