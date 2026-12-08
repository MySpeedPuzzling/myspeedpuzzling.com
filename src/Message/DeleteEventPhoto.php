<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * An event photo is removed (docs/features/galleries.md §4.2): an Official one by the event's team or an admin - its row
 * goes, its object once the removal committed (DeleteEventPhotoFiles). The uploader's own delete of a Community photo
 * (and the evidence kept while a report names it) comes with E3.
 */
readonly final class DeleteEventPhoto
{
    public function __construct(
        public string $photoId,
        public string $playerId,
    ) {
    }
}
