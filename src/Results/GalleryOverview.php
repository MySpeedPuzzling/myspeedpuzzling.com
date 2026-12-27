<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\GalleryVisibility;

/**
 * One album in its owner's list (`my_galleries`, the "Add to gallery" modal - docs/features/galleries.md §5.1
 * `GetPlayerGalleries::ownedBy()`): never shown to anybody but the owner.
 */
readonly final class GalleryOverview
{
    public function __construct(
        public string $galleryId,
        public string $title,
        public GalleryVisibility $visibility,
        public bool $linkSharedWhilePrivate,
        public bool $ownerIsPrivate,
        public bool $hiddenByModerators,
        public bool $linkStopped,
        /** Every finish of it, shown to others or not */
        public int $items,
        /** The cover finish's cover photo (the picked one, else the first item's) - null for an empty album */
        public null|string $coverPath,
        /** The people it is shown to while it is "Only people I choose" - null for every other visibility */
        public null|int $sharedWith,
        /** How many of the asked results are in it already (the "Add to gallery" modal) */
        public int $containsAsked = 0,
    ) {
    }

    public function linkWorks(): bool
    {
        return $this->visibility === GalleryVisibility::Link
            && $this->hiddenByModerators === false
            && ($this->ownerIsPrivate === false || $this->linkSharedWhilePrivate);
    }

    public function linkPaused(): bool
    {
        return $this->visibility === GalleryVisibility::Link && $this->ownerIsPrivate && $this->linkSharedWhilePrivate === false;
    }
}
