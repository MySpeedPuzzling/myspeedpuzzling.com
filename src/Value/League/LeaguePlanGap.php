<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * Why a team sees no puzzle of the plan right now, for its organisers (docs/features/leagues/puzzle-plan.md "Who sees the
 * plan") - the first that holds, in the order they are told.
 */
enum LeaguePlanGap: string
{
    // None of its people is linked to a MySpeedPuzzling account
    case NoPlayer = 'no_player';
    // Its players only picked their own names (ParticipantLinkMethod::isConfirmed())
    case ToConfirm = 'to_confirm';
    case NotStarted = 'not_started';
    case NotPlanned = 'not_planned';
    // The site keeps the puzzle back, or the night's event is not public
    case Secret = 'secret';
    // No night left
    case Over = 'over';
}
