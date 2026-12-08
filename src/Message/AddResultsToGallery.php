<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Add to gallery" (docs/features/galleries.md §4.1, D3): the owner's own finishes with a photo, appended in the order
 * given. A result that is not theirs, has no photo, is imported or is already there is skipped - the handler answers
 * how many were added and skipped (GalleryItemsAdded).
 */
readonly final class AddResultsToGallery implements SerializedByLock
{
    /**
     * @param list<string> $resultIds
     */
    public function __construct(
        public string $galleryId,
        public string $ownerId,
        public array $resultIds,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-' . strtolower($this->galleryId);
    }
}
