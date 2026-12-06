<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The photos a seller chose to show on their listing (docs/features/collections/home-collection/README.md "On a
 * listing", D3) - exactly these afterwards: a ticked private photo of the seller's copy gets a public copy, a published
 * one no longer ticked goes. Dispatched by the add / edit listing form only when it showed the photo picker.
 */
readonly final class PublishListingPhotos
{
    /**
     * @param list<string> $copyPhotoIds ticked photos of the seller's own copy of the listing's puzzle, in the order shown
     * @param list<string> $keptListingPhotoIds ticked published photos whose private photo is gone (their public copy
     *        is all there is) - every other one of those is removed
     */
    public function __construct(
        public string $playerId,
        public string $sellSwapListItemId,
        public array $copyPhotoIds,
        public array $keptListingPhotoIds = [],
    ) {
    }
}
