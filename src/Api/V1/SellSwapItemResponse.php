<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiProperty;
use SpeedPuzzling\Web\Services\Api\ApiImageUrl;

/**
 * One offer of a sell/swap list - what the website's public list shows:
 * the puzzle, listing_type (sell, swap, both, free), price with the seller's
 * currency (the seller's list-wide setting; null when not set or the
 * listing has no price), condition (new, like_new, normal, not_so_good,
 * missing_pieces), the seller's comment, whether the offer is reserved and
 * whether it is published on the marketplace. Who an offer is reserved for
 * is the seller's business and is not exposed. The four trailing objects
 * follow WishlistItemResponse (they close the item). photos: the public URLs of the photos of
 * the seller's own copy they chose to show on the listing, in their order
 * (empty for none) - never a private photo. box: set when the offer is for a
 * whole box of puzzles - price, condition, comment and photos are then of all of
 * it, and every field about a puzzle describes the first one in the box.
 */
final class SellSwapItemResponse
{
    public function __construct(
        public string $itemId,
        public string $puzzleId,
        public string $puzzleName,
        public null|string $manufacturerName,
        public int $piecesCount,
        #[ApiProperty(description: ApiImageUrl::PATH_DESCRIPTION, deprecationReason: ApiImageUrl::PATH_DEPRECATION)]
        public null|string $image,
        #[ApiProperty(description: ApiImageUrl::URL_DESCRIPTION)]
        public null|string $imageUrl,
        public string $listingType,
        public null|float $price,
        public null|string $currency,
        public string $condition,
        public null|string $comment,
        public bool $isReserved,
        public bool $isPublishedOnMarketplace,
        public string $addedAt,
        /** @var list<string> */
        public array $photos,
        #[ApiProperty(description: 'The whole box this offer is for, null for an offer of one puzzle. When `box` is set, `price` is for the whole box, not for this puzzle.')]
        public null|SellSwapBoxResponse $box,
        public PuzzleStatisticsResponse $statistics,
        public null|PuzzleDifficultyResponse $difficulty,
        public null|TimePredictionResponse $prediction,
        public null|PlayerSolvesResponse $solves,
    ) {
    }
}
