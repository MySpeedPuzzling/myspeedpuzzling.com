<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The owner's order of an album (docs/features/galleries.md §4.1): the full list of result ids from the owner page.
 * Ids not in the gallery are ignored, items missing from the list keep their relative order at the end.
 */
readonly final class ReorderGallery implements SerializedByLock
{
    /**
     * @param list<string> $order
     */
    public function __construct(
        public string $galleryId,
        public string $ownerId,
        public array $order,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-' . strtolower($this->galleryId);
    }
}
