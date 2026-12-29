<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a picture beside a puzzle's main one shows (docs/features/puzzle-pictures.md). Values are stored - never rename one.
 */
enum PuzzlePictureKind: string
{
    // The box, whole: brand, number and pieces can be read. At most one per puzzle
    case Box = 'box';
    // A further one (the back or the side of the box, another edition's box) - kept, not shown anywhere yet
    case Other = 'other';
}
