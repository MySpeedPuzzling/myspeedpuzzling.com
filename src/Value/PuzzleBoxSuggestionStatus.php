<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A moderator's answer to "Is this one box?" (PuzzleBoxSuggestion). Values are stored - never rename one.
 */
enum PuzzleBoxSuggestionStatus: string
{
    case Pending = 'pending';
    case OneBox = 'one_box';
    case SeparateBoxes = 'separate_boxes';
    // Entered twice - a merge request was started from the card
    case SamePuzzle = 'same_puzzle';
    // Nobody decided: joined into another card, answered elsewhere, or fewer than two of the puzzles are left
    case Outdated = 'outdated';
}
