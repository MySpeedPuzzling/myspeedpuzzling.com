<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

readonly final class RecapColours
{
    /**
     * @param list<RecapColourTile> $tiles the year's distinct puzzles for the mosaic, as resolved at read time (never a
     *        secret puzzle or picture), in the stored order - MosaicOrder sorts them when the mosaic is drawn
     * @param array<string, float> $families colour family => share 0..1 of the analysed solves, largest first
     * @param list<RecapColourChip> $chips only known families (RecapColourChip::SWATCHES), most solves first
     */
    public function __construct(
        public array $tiles,
        public array $families,
        public array $chips,
    ) {
    }

    /**
     * The tiles that have a picture to show
     */
    public function hasPictures(): bool
    {
        foreach ($this->tiles as $tile) {
            if ($tile->image !== null) {
                return true;
            }
        }

        return false;
    }
}
