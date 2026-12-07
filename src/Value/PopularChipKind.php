<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The one "why" chip of a popular puzzle row (docs/features/puzzle-overview/popular-puzzles.md "Why chip") - at most one
 * per row, in this priority: an event, then trending (week only), then new in the catalogue (approved inside the window).
 */
enum PopularChipKind: string
{
    /** At least 5 players and at least a third of the puzzle's players in the window came through one public event or series */
    case Event = 'event';

    /** Trending with nobody in the 4 weeks before - "New this week" */
    case NewThisWeek = 'new_this_week';

    /** Players this week >= 10 and >= 3 x the weekly average of the 4 weeks before */
    case Trending = 'trending';

    /** Approved in the catalogue inside the window */
    case New = 'new';
}
