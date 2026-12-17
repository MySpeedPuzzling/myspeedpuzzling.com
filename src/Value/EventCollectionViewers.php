<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "Who can see it?" of an event's collection (docs/features/collections/event-collections.md). The organisers and whoever
 * can add always see it, whatever is chosen - and nobody who can not see the event.
 */
enum EventCollectionViewers: string
{
    /** Everybody who sees the event, guests too */
    case Everybody = 'everybody';
    case Attendees = 'attendees';
    case Chosen = 'chosen';
}
