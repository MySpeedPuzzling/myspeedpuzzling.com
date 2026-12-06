<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PreviouslyOwned;

use SpeedPuzzling\Web\Results\CopyPhotos\CopyPhotoView;
use SpeedPuzzling\Web\Results\OwnCustomValues;

/**
 * The read-only sheet of one "Previously owned" entry - built by PreviouslyOwnedOfViewer for the signed-in owner alone:
 * the entry, the owner's own values (keyed by the entry id) and the photos of the copy (presigned, for them).
 */
readonly final class PreviouslyOwnedEntry
{
    /**
     * @param list<CopyPhotoView> $photos
     */
    public function __construct(
        public PreviouslyOwnedRow $row,
        public OwnCustomValues $ownFieldValues,
        public array $photos,
    ) {
    }
}
