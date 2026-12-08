<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The album's cover (docs/features/galleries.md §4.1): one of its finishes - its current cover photo - or null for the
 * first item
 */
readonly final class PickGalleryCover implements SerializedByLock
{
    public function __construct(
        public string $galleryId,
        public string $ownerId,
        public null|string $resultId,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-' . strtolower($this->galleryId);
    }
}
