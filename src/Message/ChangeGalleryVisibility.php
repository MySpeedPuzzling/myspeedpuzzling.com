<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\GalleryVisibility;

/**
 * Who sees an album (docs/features/galleries.md §4.1, D15): entering "Anyone with the link" takes a new link, unless
 * `$reuseOldLink` right after a stop; a private owner shares by link only after the warning (`$privateOwnerConfirmed`).
 */
readonly final class ChangeGalleryVisibility implements SerializedByLock
{
    public function __construct(
        public string $galleryId,
        public string $ownerId,
        public GalleryVisibility $visibility,
        public bool $privateOwnerConfirmed = false,
        public bool $reuseOldLink = false,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-' . strtolower($this->galleryId);
    }
}
