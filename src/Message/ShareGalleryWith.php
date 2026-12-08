<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Adds a person to the people an album is shared with (docs/features/galleries.md §4.1, "Chosen people") - the
 * ShareCollectionWith pattern. The list counts only while the album is "Chosen people"; it is kept through any other
 * visibility.
 */
readonly final class ShareGalleryWith implements SerializedByLock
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
