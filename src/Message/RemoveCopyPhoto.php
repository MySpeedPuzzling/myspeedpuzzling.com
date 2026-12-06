<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The owner removes a photo of their copy from a collection item: the row now, its objects after the commit when no
 * other row (a copy of the item in another collection) references them.
 */
readonly final class RemoveCopyPhoto
{
    public function __construct(
        public string $collectionItemId,
        public string $copyPhotoId,
        public string $playerId,
    ) {
    }
}
