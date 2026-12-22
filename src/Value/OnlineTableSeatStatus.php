<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Somebody at a lounge's table (OnlineTableSeat, venue-parts.md §4 "As built: F3")
 */
enum OnlineTableSeatStatus: string
{
    case Sitting = 'sitting';
    case Knocking = 'knocking';
    case Visiting = 'visiting';
}
