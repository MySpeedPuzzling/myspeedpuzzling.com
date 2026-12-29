<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a text that finds no puzzle as typed does find some (Services\PuzzleSearchFallback): its words in another order, or
 * a corrected text.
 */
readonly final class FallbackPuzzleSearch
{
    private function __construct(
        // What to search and mark
        public string $text,
        public int $puzzlesCount,
        public bool $inAnyOrder,
        // The text with its typing mistakes repaired - the person is told
        public null|string $correctedQuery,
    ) {
    }

    public static function inAnyOrder(string $typed, int $puzzlesCount): self
    {
        return new self($typed, $puzzlesCount, true, null);
    }

    public static function corrected(string $text, int $puzzlesCount): self
    {
        return new self($text, $puzzlesCount, false, $text);
    }
}
