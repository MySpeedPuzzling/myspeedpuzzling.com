<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The photos an import's file links to and the results they belong to (docs/features/data-import/photos.md) - numbers only.
 */
readonly final class ImportPhotos
{
    public function __construct(
        public bool $askedFor,
        /** Not tried yet, and the result is there and has no photo */
        public int $toBring,
        public int $added,
        public int $failed,
        public int $gone,
    ) {
    }

    public function isWorking(): bool
    {
        return $this->askedFor && $this->toBring > 0;
    }

    /** What the button offers */
    public function offered(): int
    {
        return $this->toBring + $this->failed;
    }

    public function hasAnything(): bool
    {
        return $this->offered() > 0 || $this->added > 0;
    }
}
