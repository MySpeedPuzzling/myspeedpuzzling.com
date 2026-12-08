<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Takes one finish out of an album (docs/features/galleries.md §4.1) - the result and its photos are untouched
 */
readonly final class RemoveResultFromGallery implements SerializedByLock
{
    public function __construct(
        public string $galleryId,
        public string $ownerId,
        public string $resultId,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-' . strtolower($this->galleryId);
    }
}
