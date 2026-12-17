<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * Who sees a league's puzzle plan (docs/features/leagues/puzzle-plan.md "Who sees the plan"). Whatever is chosen, a team's
 * own players see one puzzle of their own team - never the plan, never another team's.
 */
enum LeaguePlanVisibility: string
{
    case Organisers = 'organisers';
    case NightStart = 'night_start';
    case BeforeNight = 'before_night';
}
