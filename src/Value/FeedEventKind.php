<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a `feed_event` row tells (docs/features/home-feed/phase-2-feed.md "Data")
 */
enum FeedEventKind: string
{
    case Finish = 'finish';
    case Badge = 'badge';
    case Listing = 'listing';
    case RoundResults = 'round_results';
    case NewPuzzles = 'new_puzzles';
    case EventsWeekend = 'events_weekend';
    case DayNumbers = 'day_numbers';
}
