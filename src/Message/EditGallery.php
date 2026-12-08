<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Edit gallery" (docs/features/galleries.md §4.1): the title and the description of an album
 */
readonly final class EditGallery implements SerializedByLock
{
    public function __construct(
        public string $galleryId,
        public string $ownerId,
        public string $title,
        public null|string $description,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-' . strtolower($this->galleryId);
    }
}
