<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * One row of the "What will you bring?" picker (GetEventOfferChoices): a published listing of the seller, whether it is
 * marked for this event, and the other marketplace events it is marked for (short names, nearest first).
 */
readonly final class EventOfferChoice
{
    /**
     * @param list<string> $alsoAt
     */
    public function __construct(
        public string $itemId,
        // Null = a whole box: `puzzleName` is its name, the rest is in `box`
        public null|string $puzzleId,
        public string $puzzleName,
        // The puzzle's stored search key: every name, folded
        public null|string $searchNames,
        public null|int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        public null|float $imageRatio,
        public ListingType $listingType,
        public null|float $price,
        public PuzzleCondition $condition,
        public bool $reserved,
        public bool $bringing,
        public array $alsoAt,
        public null|OfferedBox $box = null,
    ) {
    }

    /**
     * What the picker's search reads (event_offers_picker_controller.js): every name of the puzzle, its brand and its
     * piece count, one per line, folded like the typed words (SearchText). Of a box those of every puzzle it shows.
     */
    public function searchText(): string
    {
        $brands = $this->box?->brands() ?? [$this->manufacturerName ?? ''];
        $pieces = $this->box?->pieces() ?? [$this->piecesCount];

        return ($this->searchNames ?? "\n") . implode('', array_map(static fn (string $brand): string => SearchText::fold($brand) . "\n", $brands)) . implode("\n", $pieces) . "\n";
    }
}
