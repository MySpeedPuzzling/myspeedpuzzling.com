<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * `collectionId` null = the owner's main collection (docs/features/collections/home-collection/sharing.md).
 */
readonly final class StopSharingCollectionWith
{
    public function __construct(
        public string $ownerId,
        public null|string $collectionId,
        public string $viewerId,
    ) {
    }
}
