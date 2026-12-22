<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CollectionLook;

/**
 * An organization's collection the player is a librarian of, on their own library (organization-collections.md O23). Names
 * the organization, never who holds the collection (O13).
 */
readonly final class LookedAfterCollection
{
    public function __construct(
        public string $collectionId,
        public string $collectionName,
        public string $organizationName,
        public int $itemCount,
        public CollectionLook $look,
    ) {
    }
}
