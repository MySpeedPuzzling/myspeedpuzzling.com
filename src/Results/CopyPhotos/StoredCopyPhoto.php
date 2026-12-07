<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\CopyPhotos;

use SpeedPuzzling\Web\Value\UploadedImageMetadata;

/**
 * The two private objects CopyPhotoStorage wrote for one photo of the player's own copy
 */
readonly final class StoredCopyPhoto
{
    public function __construct(
        public string $path,
        public string $thumbnailPath,
        public null|UploadedImageMetadata $uploadMetadata,
    ) {
    }
}
