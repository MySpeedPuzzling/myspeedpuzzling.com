<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleNames;

readonly final class CollectionItemOverview implements PuzzleListRow
{
    public function __construct(
        public string $collectionItemId,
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
        public null|string $comment,
        public DateTimeImmutable $addedAt,
        // How many of the puzzle the owner keeps in this collection (CollectionItem::$copies) - public like the comment
        public int $copies = 1,
        // The puzzle's barcodes as stored (`puzzle.ean`, comma separated) - the cards' EAN sort and the shelf labels
        public null|string $ean = null,
        // Not the owner's own add - who it was: GetWhoAddedPuzzles, and only for a viewer who may know (CollectionAccess::seesWhoAdded())
        public bool $addedBySomeoneElse = false,
    ) {
    }

    public function rowKey(): string
    {
        return $this->puzzleId;
    }

    /**
     * The first barcode as printed under it (EanList::display()), null without one.
     */
    public function firstEan(): null|string
    {
        if ($this->ean === null || $this->ean === '') {
            return null;
        }

        return EanList::fromStored($this->ean)->display()[0] ?? null;
    }
}
