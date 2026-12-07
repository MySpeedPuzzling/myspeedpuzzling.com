<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\CopyPhotos;

/**
 * One photo of the signed-in player's own copy as their "Your copy" sheet shows it - the object keys never leave the
 * server, only presigned GET URLs minted for the owner (CopyPhotoUrls, CopyPhotoUrls::URL_SECONDS).
 */
readonly final class CopyPhotoView
{
    public function __construct(
        public string $id,
        public null|string $caption,
        public string $url,
        public string $thumbnailUrl,
    ) {
    }
}
