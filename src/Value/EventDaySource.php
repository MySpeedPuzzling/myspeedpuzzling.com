<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where the add/edit form's suggested day came from (EventDayHint): a round of the event that used the puzzle, the
 * event's own one day, or the day most other players' results there carry - each with its own sentence
 */
enum EventDaySource: string
{
    case Round = 'round';
    case Event = 'event';
    case Results = 'results';
}
