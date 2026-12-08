<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use SpeedPuzzling\Web\Value\EventPhotoKind;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;

/**
 * A photo uploaded in the background (PhotoStash, assets/photo_upload.js) added to an event's Photos page
 * (docs/features/galleries.md §4.2). Outside any transaction: the handler reads the upload back and writes the event's
 * own JPEG to object storage; the row is RecordEventPhoto's, dispatched right after (its own transaction, under the
 * event's lock). Official photos are the team's (CompetitionEditVoter::COMPETITION_EDIT, re-checked in the handler);
 * Community photos any signed-in player's while the event is publicly visible and Community uploads are on (E3).
 */
readonly final class AddEventPhoto implements HandledOutsideTransaction
{
    public function __construct(
        public string $photoId,
        public string $competitionId,
        public string $playerId,
        public EventPhotoKind $kind,
        // The background upload's token (PhotoStash) - restored for this player only, let go once used
        public string $stashToken,
        // "I may publish these photos…" ticked (§4.4)
        public bool $rightsConfirmed,
        // What the browser read from the photo before it shrank it (docs/features/upload-image-metadata.md)
        public null|UploadedImageMetadata $browserMetadata = null,
    ) {
    }
}
