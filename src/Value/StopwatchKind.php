<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What the people of a stopwatch have to do with its clock
 */
enum StopwatchKind: string
{
    // One clock on one phone, the people are names for the result
    case Own = 'own';
    // The same start, and everybody stops their own clock
    case Each = 'each';
    // One clock on several phones. Nothing writes it yet: here already, so that the release before the one that does can read it
    case Together = 'together';
}
