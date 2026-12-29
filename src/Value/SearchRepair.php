<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A folded search text with its mistyped words replaced (SearchTypingMistakes::repairs()) - a suggestion: whether any
 * puzzle is found by it is not known here.
 */
readonly final class SearchRepair
{
    public function __construct(
        public string $text,
        // Typing mistakes put right in the whole text
        public int $edits,
        // How many puzzles hold the rarest of the words put in
        public int $puzzles,
    ) {
    }
}
