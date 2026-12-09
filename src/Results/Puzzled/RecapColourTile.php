<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

/**
 * One puzzle of the colour slide's mosaic: its picture's storage path (null: a puzzle without a picture - a tile of its
 * colour) and its main colour from the `colors` analysis (null: not analysed - the mosaic reads it off the picture)
 */
readonly final class RecapColourTile
{
    public function __construct(
        public string $puzzleId,
        public null|string $image,
        public null|string $hex,
    ) {
    }
}
