<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * When the lounge of an online event's day opens (docs/features/online-competitions/venue-parts.md §4 "As built: when it
 * opens") - the event's choice, `Competition::$onlineLoungeOpens`; nothing chosen = FirstStart, the rule from before the
 * choice. A round starts when its clock does, never at its planned time.
 */
enum LoungeOpens: string
{
    // For whoever is done in a round of the day (LoungeAccess::notFinishedAmong()) - the preset of a new online event
    case Finished = 'finished';
    // For everybody of the event who is not solving, once a round of the day has started
    case FirstStart = 'first_start';
    // No lounge at all
    case Nobody = 'nobody';
}
