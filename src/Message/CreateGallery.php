<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\GalleryVisibility;

/**
 * "New gallery" (docs/features/galleries.md §4.1): an album of the owner's own finishes, optionally with its first
 * results (from "Add to gallery" → New gallery). Free players make up to GalleryLimits::FREE albums, members as many as
 * they like (Q 7, on wherever galleries are). Locked per owner: two creates at once never pass the cap.
 */
readonly final class CreateGallery implements SerializedByLock
{
    /**
     * @param list<string> $resultIds
     */
    public function __construct(
        public string $galleryId,
        public string $ownerId,
        public string $title,
        public null|string $description,
        public GalleryVisibility $visibility,
        public bool $privateOwnerConfirmed = false,
        public array $resultIds = [],
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-owner-' . strtolower($this->ownerId);
    }
}
