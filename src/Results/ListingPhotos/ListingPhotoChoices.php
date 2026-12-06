<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ListingPhotos;

use SpeedPuzzling\Web\Results\CopyPhotos\CopyPhotoView;

/**
 * The "Show on the listing" picker of the seller's own listing form (docs/features/collections/home-collection/
 * README.md "On a listing", D3): the photos of their copy (presigned thumbnails, for them alone) and, on an edit, which
 * of them the listing shows - plus the photos it shows whose private photo is gone (only the public copy is left).
 */
readonly final class ListingPhotoChoices
{
    public const string INPUT = 'listing_photos';
    public const string INPUT_KEPT = 'listing_photos_kept';
    public const string INPUT_SHOWN = 'listing_photos_shown';

    /**
     * @param list<CopyPhotoView> $photos the seller's photos of their copy, in their order
     * @param array<string, true> $shown copy photo ids the listing shows now
     * @param list<array{id: string, path: string}> $orphans photos the listing shows whose private photo is gone (public keys)
     * @param null|array<string, true> $keptOrphans the orphans ticked - null = all of them (as stored)
     */
    public function __construct(
        public array $photos = [],
        public array $shown = [],
        public array $orphans = [],
        public null|array $keptOrphans = null,
    ) {
    }

    public function isOrphanKept(string $listingPhotoId): bool
    {
        return $this->keptOrphans === null || isset($this->keptOrphans[$listingPhotoId]);
    }

    public function isEmpty(): bool
    {
        return $this->photos === [] && $this->orphans === [];
    }

    public function isShown(string $copyPhotoId): bool
    {
        return isset($this->shown[$copyPhotoId]);
    }
}
