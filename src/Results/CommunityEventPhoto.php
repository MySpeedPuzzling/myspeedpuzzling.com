<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * One photo a player uploaded to an event's Community tab (docs/features/galleries.md §3.3, E3), as this viewer may see
 * it (GetEventPhotos::community()):
 * - the uploader's credit - all null when the uploader is masked for this viewer (a private profile they may not see, or,
 *   in the team's manage mode, a player in a block relation with the viewer): "A puzzler", no id anywhere on the page
 *   (the stored path carries none either);
 * - `$mine`: the viewer uploaded it (Delete; their own held photo carries no mark - D16);
 * - `$hidden`: hidden from the event by its team - only ever true for the team (Show again) and the uploader ("Hidden
 *   from the event by the organiser");
 * - `$held`: waits for a reveal (EventPhotosHold) - only ever true in the team's view (the mark);
 * - `$blocked`: the team's manage mode lists a photo of a player in a block relation with the viewer (masked) - no
 *   Report / Block there.
 */
readonly final class CommunityEventPhoto
{
    public function __construct(
        public string $id,
        public string $path,
        public DateTimeImmutable $uploadedAt,
        public null|string $uploaderId,
        public null|string $uploaderName,
        public null|string $uploaderCode,
        public null|string $uploaderAvatar,
        public null|CountryCode $uploaderCountry,
        public bool $mine,
        public bool $hidden = false,
        public bool $held = false,
        public bool $blocked = false,
    ) {
    }

    public function isMasked(): bool
    {
        return $this->uploaderId === null;
    }
}
