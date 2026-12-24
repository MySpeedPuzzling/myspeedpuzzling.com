<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The one sentence under the time of a result detail. Never "slower": then there is none.
 */
enum PuzzleResultSentenceKind: string
{
    case FasterThanFirst = 'faster_than_first';
    case FasterThanMedian = 'faster_than_median';
    case FirstTime = 'first_time';
}
