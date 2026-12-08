<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What AddResultsToGallery (and CreateGallery's first results) did: how many finishes went in, how many were skipped
 * (already there, not the owner's, without a photo, imported)
 */
readonly final class GalleryItemsAdded
{
    public function __construct(
        public int $added,
        public int $skipped,
    ) {
    }
}
