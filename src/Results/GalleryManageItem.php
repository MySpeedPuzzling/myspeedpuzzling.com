<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\GalleryItemState;

/**
 * One finish of an album on its owner's page (`my_gallery`, docs/features/galleries.md §6.2): every item, whether it
 * is shown to others or not (and why). The photos are the owner's own - they may edit the result, or it says
 * NotYours and shows no photo.
 */
readonly final class GalleryManageItem
{
    /**
     * @param list<string> $photos stored paths, the cover first (none for NotYours / NoPhoto)
     */
    public function __construct(
        public string $resultId,
        public string $puzzleId,
        public string $puzzleName,
        public DateTimeImmutable $solvedAt,
        public DatePrecision $solvedAtPrecision,
        public array $photos,
        public GalleryItemState $state,
        public bool $isCover,
    ) {
    }
}
