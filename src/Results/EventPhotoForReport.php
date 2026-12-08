<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\EventPhotoKind;

/**
 * An event photo a player may report or block its uploader from (GetEventPhotos::seenBy(), docs/features/galleries.md
 * §4.3): one they can see on the event's Photos page that is not their own. `$uploaderId` is the Community uploader
 * (null for an Official photo, which is the event's) - for the report's record and the block, never shown.
 */
readonly final class EventPhotoForReport
{
    public function __construct(
        public string $photoId,
        public string $competitionId,
        public string $competitionName,
        public EventPhotoKind $kind,
        public string $path,
        public null|string $uploaderId,
    ) {
    }
}
