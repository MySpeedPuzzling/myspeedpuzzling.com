<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\HowPuzzleLeft;
use SpeedPuzzling\Web\Value\ListingType;

readonly final class SoldSwappedItemOverview
{
    public function __construct(
        public string $soldSwappedItemId,
        // Null = a whole box: `puzzleName` is its name, the rest is in `box`
        public null|string $puzzleId,
        public string $puzzleName,
        public null|string $puzzleIdentificationNumber,
        public null|int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        public null|float $imageRatio,
        public ListingType $listingType,
        public null|float $price,
        public null|string $currency,
        public null|HistoryPerson $buyer,
        public DateTimeImmutable $soldAt,
        public null|OfferedBox $box = null,
    ) {
    }

    /** Null for a "Sell or swap" listing: this row does not keep which of the two happened */
    public function how(): null|HowPuzzleLeft
    {
        return $this->listingType === ListingType::Both ? null : HowPuzzleLeft::fromListing($this->listingType);
    }
}
