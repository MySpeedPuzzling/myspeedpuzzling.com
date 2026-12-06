<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * How many of the puzzle the owner keeps in that collection, 1 to CollectionItem::MAX_COPIES - from the "Your copy"
 * sheet (docs/features/collections/home-collection/README.md "Your copy", D4). Public like the comment.
 */
readonly final class ChangeCollectionItemCopies
{
    public function __construct(
        public string $collectionItemId,
        public string $playerId,
        public int $copies,
    ) {
    }
}
