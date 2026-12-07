<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * How many photos of a puzzle's / a player's results are shown to the viewer (docs/features/result-photos.md "As built:
 * phase 3"): the "N player photos" link under the puzzle's box, "N photos" on a profile and the grids' count.
 */
readonly final class SharedResultPhotosSummary
{
    public function __construct(
        public int $count,
    ) {
    }

    public static function none(): self
    {
        return new self(0);
    }

    public function hasAny(): bool
    {
        return $this->count > 0;
    }
}
