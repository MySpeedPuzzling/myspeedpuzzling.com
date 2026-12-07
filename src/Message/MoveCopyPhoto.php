<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\CopyPhotoMove;

/**
 * The owner moves a photo of their copy one place left or right among the item's photos.
 */
readonly final class MoveCopyPhoto
{
    public function __construct(
        public string $collectionItemId,
        public string $copyPhotoId,
        public string $playerId,
        public CopyPhotoMove $direction,
    ) {
    }
}
