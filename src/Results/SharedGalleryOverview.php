<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\GalleryVisibility;

/**
 * An album as somebody meets it in a list (docs/features/galleries.md §5.1): on its owner's profile
 * (GetPlayerGalleries::onProfile(), the row and `player_galleries`) or in "Shared with you" (sharedWith()). Read for the
 * viewer only after the gallery's gate (§3.2) said yes in the same statement; its cover and count are what the gallery
 * page shows this viewer (the guest listing's conditions, GetPlayerGalleriesTest).
 */
readonly final class SharedGalleryOverview
{
    public function __construct(
        public string $galleryId,
        public string $title,
        public GalleryVisibility $visibility,
        /** The gallery page is reached by it (§3.2: the matrix is for a gallery reached by its token) */
        public string $shareToken,
        public string $ownerId,
        public null|string $ownerName,
        public string $ownerCode,
        public null|string $ownerAvatar,
        /** The cover finish's cover photo this viewer is shown - null when they are shown none */
        public null|string $coverPath,
        public int $photos,
        /** For the owner alone: the people an "Only people I choose" album is shown to. Anybody else: null, never read */
        public null|int $sharedWith,
    ) {
    }
}
