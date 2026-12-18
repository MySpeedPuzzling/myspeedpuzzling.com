<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use SpeedPuzzling\Web\Value\PuzzleNames;

/**
 * What the "Your copy" sheet shows of one collection item beside its form (docs/features/collections/home-collection/
 * README.md "Your copy") - the owner's own item, read in one statement (GetYourCopy). Nothing of the owner's own
 * values: those are read by their viewer-bound reader alone.
 */
readonly final class YourCopy
{
    /**
     * @param list<null|string> $alsoIn the names of the player's other collections that hold the puzzle - null = the main one
     */
    public function __construct(
        public string $itemId,
        public string $puzzleId,
        public string $puzzleName,
        public PuzzleNames $puzzleAlternativeNames,
        public null|string $brandName,
        public int $piecesCount,
        // The stored path of the puzzle's picture - null while it is hidden (a competition's secret puzzle) or none
        public null|string $image,
        public null|float $imageRatio,
        // Null = the main collection
        public null|string $collectionId,
        public null|string $collectionName,
        public null|CollectionType $collectionType,
        // The collection belongs to an organization: its puzzles are the club's (organization-collections.md O3)
        public bool $collectionOfOrganization,
        // Who can see the collection - and so the comment and the number of copies
        public CollectionVisibility $collectionVisibility,
        public array $alsoIn,
        public bool $lentOut,
        // Who holds it now: a player's name (or #CODE), or the name typed for somebody without an account
        public null|string $lentTo,
    ) {
    }

    /**
     * Copies and their photos are of puzzles the player has (OwnedCollectionItem).
     */
    public function countsAsOwned(): bool
    {
        return OwnedCollectionItem::in($this->collectionType, $this->collectionOfOrganization);
    }

    /**
     * The comment and the copies are seen by everybody only on a public collection; anything else is quieter.
     */
    public function isSeenByEverybody(): bool
    {
        return $this->collectionVisibility === CollectionVisibility::Public;
    }
}
