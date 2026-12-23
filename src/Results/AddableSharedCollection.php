<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CollectionLook;

/**
 * Somebody else's collection the viewer may add one puzzle to ("Shared with you" in the puzzle's "Add to collection").
 */
readonly final class AddableSharedCollection
{
    public function __construct(
        public string $collectionId,
        public string $collectionName,
        public null|string $ownerName,
        public string $ownerCode,
        public CollectionLook $look,
        public bool $hasPuzzle,
        public bool $addedByViewer,
        // Shown in place of the owner (SharedCollectionOverview::$organizationName)
        public null|string $organizationName = null,
    ) {
    }
}
