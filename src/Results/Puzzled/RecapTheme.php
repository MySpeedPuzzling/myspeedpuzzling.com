<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

/**
 * A picture tag (`<facet>.<key>`, PuzzleTaxonomy) and how many distinct puzzles of the year carry it.
 */
readonly final class RecapTheme
{
    public function __construct(
        public string $tag,
        public int $puzzles,
    ) {
    }
}
