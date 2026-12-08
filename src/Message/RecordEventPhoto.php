<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\EventPhotoKind;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;

/**
 * The row of an event photo whose object AddEventPhoto has just written (docs/features/galleries.md §4.2). Under the
 * event's lock for every kind: the cap is checked again there, an official photo takes the place after the last one,
 * and whether it is held for a reveal (EventPhotosHold) is decided at that moment. Thrown = nothing recorded: the caller
 * deletes the object it wrote.
 */
readonly final class RecordEventPhoto implements SerializedByLock
{
    public function __construct(
        public string $photoId,
        public string $competitionId,
        public string $playerId,
        public EventPhotoKind $kind,
        public string $path,
        public null|UploadedImageMetadata $uploadMetadata,
        public DateTimeImmutable $rightsConfirmedAt,
    ) {
    }

    public function lockKey(): string
    {
        return HideResultFromEventPhotos::lockKeyOf($this->competitionId);
    }
}
