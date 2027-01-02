<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Unlisted;

/**
 * What came of a solve typed, changed or deleted by hand on an unlisted puzzle.
 */
enum UnlistedSolveOutcome: string
{
    case Done = 'done';
    /** The puzzle has one with the same day, time and number of people: a second one would be the same result when it is matched */
    case AlreadyThere = 'already_there';
    /** A match or its Undo is at work (or waits for tomorrow) */
    case AtWork = 'at_work';
    /** The puzzle is matched: a new solve belongs to the puzzle of the database */
    case Matched = 'matched';
}
