<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PuzzleQa;

/**
 * One of the player's own questions, answers or tips on "Your questions and tips" (docs/features/home-feed/
 * phase-5-puzzle-qa.md "Your questions and tips"): the entry as its author is shown it (answer counts and Helpful counts
 * of what the author is shown, the routing state of an own question) and the puzzle it is about. Never the question
 * behind an own answer, its asker or anybody else's words.
 */
readonly final class PuzzleQaOwnEntry
{
    public function __construct(
        public PuzzleQaEntryView $entry,
        public string $puzzleName,
        public null|string $puzzleImage,
    ) {
    }
}
