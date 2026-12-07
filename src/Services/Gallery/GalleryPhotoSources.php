<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Gallery;

use SpeedPuzzling\Web\Value\GallerySource;

/**
 * The GalleryPhotoSource of each GallerySource - exhaustive, so a new source cannot be stored without its candidates
 */
readonly final class GalleryPhotoSources
{
    public function __construct(
        private AlbumItemsSource $albumItemsSource,
        private PhotoWallSource $photoWallSource,
    ) {
    }

    public function of(GallerySource $source): GalleryPhotoSource
    {
        return match ($source) {
            GallerySource::Album => $this->albumItemsSource,
            GallerySource::PhotoWall => $this->photoWallSource,
        };
    }
}
