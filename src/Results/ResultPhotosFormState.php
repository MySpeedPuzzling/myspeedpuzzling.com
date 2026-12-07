<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\ResultPhoto;

/**
 * The photo row of the add/edit form as it opens (docs/features/result-photos.md): its photos in order - the cover
 * first - and how many photos of a refused submit could not be kept (their token expired).
 */
readonly final class ResultPhotosFormState
{
    /**
     * @param list<ResultPhotoTile> $tiles
     */
    public function __construct(
        public array $tiles,
        public bool $editing,
        public int $lost = 0,
        public int $max = ResultPhoto::MAX_PHOTOS,
        // "Show to others" as it opens; null = the switch is not shown (somebody else added the result)
        public null|bool $public = null,
    ) {
    }
}
