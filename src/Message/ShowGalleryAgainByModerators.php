<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Show again" of a gallery the moderators hid (docs/features/galleries.md §4.3)
 */
readonly final class ShowGalleryAgainByModerators implements SerializedByLock
{
    public function __construct(
        public string $galleryId,
        public string $adminId,
        public null|string $reason = null,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-' . strtolower($this->galleryId);
    }
}
