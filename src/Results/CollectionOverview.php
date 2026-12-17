<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;

readonly final class CollectionOverview
{
    public function __construct(
        public string $playerId,
        public null|string $collectionId,
        public string $name,
        public null|string $description,
        public CollectionVisibility $visibility,
        // Null = the main collection or another built-in list
        public null|CollectionType $type = null,
    ) {
    }

    /**
     * Does it hold the player's own puzzles (OwnedCollectionItem)? Only those have copies, photos of them and labels,
     * and can be lent or sold from here.
     */
    public function countsAsOwned(): bool
    {
        return OwnedCollectionItem::in($this->type);
    }
}
