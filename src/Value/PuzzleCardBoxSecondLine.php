<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The line under the viewer's time on the puzzle's card (PuzzleCardBox)
 */
enum PuzzleCardBoxSecondLine: string
{
    /** The likely time for them alone, the range the lists show: their next try, or the first one alone */
    case Likely = 'likely';
    /** Everybody's usual time, for somebody without any pace: never called theirs */
    case Community = 'community';
    case TooLittleData = 'too_little_data';
    case BarHigh = 'bar_high';
    case ForMembers = 'for_members';
    case Waiting = 'waiting';
}
