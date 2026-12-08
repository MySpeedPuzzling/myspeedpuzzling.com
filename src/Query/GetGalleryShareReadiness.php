<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Results\GalleryShareReadiness;

/**
 * docs/features/galleries.md §4.1 `GalleryShareReadiness::of()` - one statement: the owner's page's items
 * (GetGalleryManageItems, the same states its badges show), counted. For the owner only - their private finishes are
 * in it.
 */
readonly final class GetGalleryShareReadiness
{
    public function __construct(
        private GetGalleryManageItems $getGalleryManageItems,
    ) {
    }

    public function of(string $galleryId, string $ownerId): GalleryShareReadiness
    {
        return GalleryShareReadiness::fromItems($this->getGalleryManageItems->of($galleryId, $ownerId));
    }
}
