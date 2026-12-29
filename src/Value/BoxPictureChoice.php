<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What saving a puzzle's record does with its box picture (BoxPictureChange).
 */
enum BoxPictureChoice: string
{
    case Keep = 'keep';
    case Remove = 'remove';
    case Upload = 'upload';
    // A picture the storage has already - an earlier one from the puzzle's history
    case Copy = 'copy';
}
