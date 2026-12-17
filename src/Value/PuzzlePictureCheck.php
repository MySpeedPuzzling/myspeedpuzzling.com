<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a moderator's "Picture is fine" on "Puzzles needing improvement" says about the picture
 * (docs/features/puzzles-needing-improvement.md "Picture is fine"). Two claims, remembered apart: a picture that does
 * show the puzzle may still be too small.
 */
enum PuzzlePictureCheck: string
{
    // Against "Check the picture: may not show the puzzle"
    case ShowsPuzzle = 'shows-puzzle';
    // Against "Low resolution" / "Small in the photo"
    case GoodResolution = 'good-resolution';
}
