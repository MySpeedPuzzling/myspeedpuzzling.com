<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;

/**
 * One puzzle of the buyer's own sell/swap list offered in exchange - `listingId` null once it left their list. Without id,
 * name, pieces, brand and picture while the puzzle is kept secret from the seller.
 * Of a whole box as in ListingRequestItemOverview.
 */
final readonly class ListingRequestOfferOverview
{
    public function __construct(
        public null|string $puzzleId,
        public null|string $puzzleName,
        public null|int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        public ListingType $listingType,
        public PuzzleCondition $condition,
        public null|string $listingId,
        public null|OfferedBox $box = null,
    ) {
    }

    public function isSecret(): bool
    {
        return $this->puzzleName === null;
    }
}
