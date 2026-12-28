<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The line under the viewer's best time on the puzzle's card (PuzzleCardBox)
 */
enum PuzzleCardBoxSecondLine: string
{
    case NextTry = 'next_try';
    case BarHigh = 'bar_high';
    case ForMembers = 'for_members';
    case Waiting = 'waiting';
}
