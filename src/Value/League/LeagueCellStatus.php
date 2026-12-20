<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * The closed list of what one week cell of a team shows (the substitute mark is a separate flag on the cell).
 */
enum LeagueCellStatus: string
{
    // The team's best score of the week, kept in the total
    case Scored = 'scored';
    // Scored, but not one of the best N
    case Dropped = 'dropped';
    // A counted week without a score that adds nothing (not_counted)
    case Missed = 'missed';
    // A counted week without a score that scores the worst of the week or the time limit
    case MissedScored = 'missed_scored';
    // An unfinished result of a round without a time limit - it cannot be scored
    case UnfinishedWithoutLimit = 'unfinished_without_limit';
    // A counted week whose night of the team is not recorded yet (organiser view) - nothing scored, not missed
    case Waiting = 'waiting';
    // The week does not count (not yet, or never)
    case NotCounted = 'not_counted';
    // Divisions from the event (moving-divisions.md Part 1): the team played this week in another division - that
    // division's mark, muted, no value of its own (a missed week without a score: 0 in points modes)
    case PlayedElsewhere = 'played_elsewhere';
}
