<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\ListingRequestItemStatus;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;

/**
 * One listing of a listing request as asked (type, price, currency and condition copied then) and how the listing is now
 * (null when it left the list). Without id, name, pieces, brand and picture while the puzzle is kept secret from the buyer.
 * Of a whole box: `box`, its name is `puzzleName`; without its puzzles once the listing is gone.
 */
final readonly class ListingRequestItemOverview
{
    public function __construct(
        public string $itemId,
        public null|string $puzzleId,
        public null|string $puzzleName,
        public null|int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        public ListingRequestItemStatus $status,
        public ListingType $listingType,
        public null|float $price,
        public null|string $currency,
        public PuzzleCondition $condition,
        public bool $reservedByRequest,
        public null|string $listingId,
        public null|float $currentPrice,
        // The listing is reserved right now for the request's buyer / for somebody else
        public bool $reservedForBuyer,
        public bool $reservedForSomebodyElse,
        public null|OfferedBox $box = null,
    ) {
    }

    public function isSecret(): bool
    {
        return $this->puzzleName === null;
    }

    public function hasPrice(): bool
    {
        return $this->price !== null && $this->price > 0
            && ($this->listingType === ListingType::Sell || $this->listingType === ListingType::Both);
    }

    public function priceChanged(): bool
    {
        return $this->listingId !== null && $this->currentPrice !== $this->price;
    }
}
