<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Delete gallery" (docs/features/galleries.md §4.1): the album with its items goes, the photos stay on their results
 */
readonly final class DeleteGallery implements SerializedByLock
{
    public function __construct(
        public string $galleryId,
        public string $ownerId,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-owner-' . strtolower($this->ownerId);
    }
}
