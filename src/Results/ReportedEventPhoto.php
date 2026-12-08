<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\EventPhotoKind;

/**
 * A reported event photo as the moderation dashboard shows it now (docs/features/galleries.md §7): the photo, its event,
 * kind and uploader (admins see everyone), and what happened to it - hidden by the event's team, or deleted by its
 * uploader while the report waited (kept as evidence until the report is resolved). Null in the overview once the row is
 * gone (removed by the moderators, or the event deleted).
 */
readonly final class ReportedEventPhoto
{
    public function __construct(
        public string $photoId,
        public string $path,
        public EventPhotoKind $kind,
        public string $competitionId,
        public string $competitionName,
        public bool $hiddenByTeam,
        public bool $removedByUploader,
    ) {
    }
}
