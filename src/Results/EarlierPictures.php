<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Both pictures a puzzle had before one line of its history changed them (EarlierPuzzlePictures::both()).
 */
readonly final class EarlierPictures
{
    public function __construct(
        public EarlierPuzzlePicture $main,
        // Null: it had no box picture
        public null|EarlierPuzzlePicture $box,
    ) {
    }
}
