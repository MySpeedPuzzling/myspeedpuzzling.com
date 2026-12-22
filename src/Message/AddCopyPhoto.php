<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A photo of the player's own copy, added to one of their collection items
 * (docs/features/collections/home-collection/README.md "Photos of your copy"). The photo is a file: the one the browser
 * uploaded in the background, restored from the PhotoStash by its token, or the one a form without JavaScript sent.
 */
readonly final class AddCopyPhoto
{
    public function __construct(
        public UuidInterface $copyPhotoId,
        public string $collectionItemId,
        public string $playerId,
        public UploadedFile $photo,
        // What the browser read from the photo before it shrank it (docs/features/upload-image-metadata.md)
        public null|UploadedImageMetadata $browserMetadata = null,
        // Never beside a photo that is there already (the photos of an import) - refused as when the item is full
        public bool $onlyWithoutPhoto = false,
    ) {
    }
}
