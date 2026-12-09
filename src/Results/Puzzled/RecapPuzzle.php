<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

/**
 * A puzzle of a "Puzzled" story, resolved at read time - `image` is null while the puzzle's picture is secret
 * (`pictureHidden`).
 */
readonly final class RecapPuzzle
{
    public function __construct(
        public string $puzzleId,
        public string $name,
        public null|string $brandName,
        public null|string $image,
        public int $piecesCount,
        public bool $pictureHidden = false,
    ) {
    }
}
