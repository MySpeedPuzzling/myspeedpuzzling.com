<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "Who can add puzzles?" to an event's collection (docs/features/collections/event-collections.md). The organisers always
 * can, whatever is chosen.
 */
enum EventCollectionAdders: string
{
    case Organisers = 'organisers';
    case Chosen = 'chosen';
    case Attendees = 'attendees';
    /** Everybody signed in */
    case Everybody = 'everybody';
}
