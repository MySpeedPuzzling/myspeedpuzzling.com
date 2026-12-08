<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DatePrecision;

/**
 * One of the owner's finishes with a photo in the bulk picker (`photos_select`, `gallery_pick` - docs/features/
 * galleries.md §6.4): its cover, whether it is in the target gallery already, whether others are shown its photos.
 */
readonly final class GalleryPickerResult
{
    public function __construct(
        public string $resultId,
        public string $puzzleName,
        public DateTimeImmutable $solvedAt,
        public DatePrecision $solvedAtPrecision,
        public string $coverPath,
        public int $photos,
        public bool $inGallery,
        public bool $shownToOthers,
    ) {
    }
}
