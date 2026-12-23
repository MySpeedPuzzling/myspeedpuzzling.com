<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CollectionVisibility;

readonly final class PuzzleCollectionOverview
{
    public function __construct(
        public string $collectionItemId,
        public null|string $collectionId,
        public string $collectionName,
        public CollectionVisibility $visibility,
        public DateTimeImmutable $addedAt,
        // OwnedCollectionItem: the player has the puzzle - or it is only on a list of theirs
        public bool $isOwned,
        // BareCollectionItem: nothing is lost when it goes
        public bool $isBare,
    ) {
    }
}
