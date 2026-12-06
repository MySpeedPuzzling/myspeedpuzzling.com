<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One text as LIKE patterns of a names key (one line per name, a newline before the first and after the last) - a
 * whole name, a name or a word of it starting with it, a name containing it. PuzzleSearchQuery builds them for the
 * typed text without its punctuation (PuzzleTextSearch: the punctuation tiers).
 */
readonly final class NameLinePatterns
{
    private function __construct(
        public string $contains,
        public string $whole,
        public string $start,
        public string $wordStart,
    ) {
    }

    public static function of(string $folded): self
    {
        $escaped = addcslashes($folded, '\\%_');

        return new self(
            contains: '%' . $escaped . '%',
            whole: "%\n" . $escaped . "\n%",
            start: "%\n" . $escaped . '%',
            wordStart: '% ' . $escaped . '%',
        );
    }
}
