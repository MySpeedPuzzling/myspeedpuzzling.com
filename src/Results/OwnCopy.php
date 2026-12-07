<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * "You own this" (docs/features/collections/home-collection/README.md "Owner tools"): the signed-in player has the
 * puzzle in their collections - how many copies (in two collections: the larger number) and the item "Your copy"
 * opens (the main collection's first, else the oldest).
 */
readonly final class OwnCopy
{
    public function __construct(
        public string $collectionItemId,
        public int $copies,
    ) {
    }
}
