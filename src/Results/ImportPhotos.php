<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The photos an import's file links to and that have a place here (docs/features/data-import/photos.md) - numbers only.
 */
readonly final class ImportPhotos
{
    public function __construct(
        /** Asked for and not settled yet: what waits comes by itself. Else it takes a press - also when more came since */
        public bool $underWay,
        /** Not tried yet (or right now), and their result or owned puzzle has no photo */
        public int $toBring,
        public int $added,
        public int $failed,
        public int $gone,
        /** Of puzzles kept as unlisted: no place for a photo until the puzzle is matched with one of the catalogue */
        public int $forMatch = 0,
    ) {
    }

    public function isWorking(): bool
    {
        return $this->underWay && $this->toBring > 0;
    }

    /** What the button offers */
    public function offered(): int
    {
        return $this->toBring + $this->failed;
    }

    public function hasAnything(): bool
    {
        return $this->offered() + $this->added + $this->gone + $this->forMatch > 0;
    }
}
