<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The parts of the notifications list, in their order (docs/features/notifications.md "The headings")
 */
enum NotificationSection: string
{
    // News about the reader: what is new, and today's - it does not sink under finishes once it was seen
    case ForYou = 'for_you';
    case NewFinishes = 'new_finishes';
    case Today = 'today';
    case ThisWeek = 'this_week';
    case Earlier = 'earlier';
}
