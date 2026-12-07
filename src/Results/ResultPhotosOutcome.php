<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What StoreResultPhotos did: how many photos the form listed could not be kept (a token that expired, a file that is
 * no picture, a storage failure) - the player is told on the next page.
 */
readonly final class ResultPhotosOutcome
{
    public function __construct(
        public int $notSaved,
    ) {
    }
}
