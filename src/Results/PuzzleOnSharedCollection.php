<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A puzzle on a collection shared with the viewer, for the page where they add to it.
 */
readonly final class PuzzleOnSharedCollection
{
    public function __construct(
        public string $puzzleId,
        public string $puzzleName,
        public int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        public null|float $imageRatio,
        public bool $addedByViewer,
    ) {
    }
}
