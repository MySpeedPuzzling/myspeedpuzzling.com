<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A listed word near a typed one (SearchWordList::near()): how many typing mistakes away and how many puzzles hold it.
 */
readonly final class SearchWordMatch
{
    public function __construct(
        public string $word,
        public int $edits,
        public int $puzzles,
    ) {
    }
}
