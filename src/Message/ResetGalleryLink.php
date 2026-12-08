<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Reset link" of an album (docs/features/galleries.md §4.1): a new token - the old link and its card answer 404
 */
readonly final class ResetGalleryLink implements SerializedByLock
{
    public function __construct(
        public string $galleryId,
        public string $ownerId,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-' . strtolower($this->galleryId);
    }
}
