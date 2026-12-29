<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\StoredPicture;

/**
 * A picture a line of the puzzle's history replaced, and the stored file it can be copied from (EarlierPuzzlePictures).
 */
readonly final class EarlierPuzzlePicture
{
    public function __construct(
        public string $decisionId,
        public StoredPicture $stored,
        // A box picture's uploader, when the line kept one
        public null|string $addedById = null,
    ) {
    }
}
