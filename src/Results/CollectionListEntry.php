<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One puzzle of a collection as the search, the filters and the orders of its page need it (GetCollectionItems::entriesOf())
 */
readonly final class CollectionListEntry
{
    public function __construct(
        public string $puzzleId,
        public string $name,
        // The stored search keys - every name, every code, folded, a line each
        public string $searchNames,
        public string $searchCodes,
        public int $piecesCount,
        public null|string $brandName,
        // The barcodes as stored (`puzzle.ean`)
        public null|string $ean,
        // Of a collection, as its row shows it to everybody who may see the list
        public null|string $comment = null,
        // What its row is called when that is not the puzzle (UnsolvedPuzzleItem::rowKey())
        public null|string $rowKey = null,
        // Its row in the collection when somebody else than the owner put it there (WhoAddedPuzzles)
        public null|string $addedItemId = null,
    ) {
    }
}
