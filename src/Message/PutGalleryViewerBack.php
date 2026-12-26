<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Undo of StopSharingGalleryWith: on the list again, since the day they were there before.
 */
readonly final class PutGalleryViewerBack implements SerializedByLock
{
    public function __construct(
        public string $galleryId,
        public string $ownerId,
        public string $viewerId,
        public DateTimeImmutable $addedAt,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-' . strtolower($this->galleryId);
    }
}
