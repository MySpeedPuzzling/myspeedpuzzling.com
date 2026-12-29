<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why a suggested change of a box was closed without a review (PuzzleBoxChangeRequest). Values are stored - never rename
 * one.
 */
enum PuzzleBoxChangeOutdatedReason: string
{
    // The box has everything it suggests
    case AlreadyApplied = 'already_applied';
    // Whoever suggested it took it back
    case Withdrawn = 'withdrawn';
    // A moderator undid the box
    case BoxGone = 'box_gone';
}
