<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Remove photo" on a reported event photo in the moderation dashboard (docs/features/galleries.md §4.2, §7): the row
 * goes, the object once that committed (DeleteEventPhotoFiles), the moderation history keeps a record
 * (ModerationActionType::EventPhotoRemoved). Also a photo its uploader already removed while the report waited. No purge
 * of cached copies (Q 8) - they expire on their own.
 */
readonly final class RemoveEventPhotoByModerators
{
    public function __construct(
        public string $photoId,
        public string $adminId,
        public null|string $reason = null,
    ) {
    }
}
