<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionSource;

/**
 * Puzzles of one brand with one barcode, and what says that the box holds several (GetPuzzleBoxCandidates).
 */
readonly final class PuzzleBoxCandidate
{
    /**
     * @param list<string> $puzzleIds
     */
    public function __construct(
        public array $puzzleIds,
        public PuzzleBoxSuggestionSource $source,
    ) {
    }
}
