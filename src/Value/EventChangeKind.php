<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What changed at an event somebody is going to (docs/features/event-changed.md)
 */
enum EventChangeKind: string
{
    /** The day or the time of one of their rounds */
    case Start = 'start';
    /** The day of the event, for somebody who is in no round (yet) */
    case Day = 'day';
    case Place = 'place';
    /** Their table in one of their rounds */
    case Table = 'table';
}
