<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Takes a person off the people an album is shared with (docs/features/galleries.md §4.1) - never locked by anything:
 * taking visibility away always works
 */
readonly final class StopSharingGalleryWith implements SerializedByLock
{
    public function __construct(
        public string $galleryId,
        public string $ownerId,
        public string $viewerId,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-' . strtolower($this->galleryId);
    }
}
