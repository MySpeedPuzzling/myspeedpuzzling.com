<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * What the plan tells the organiser about itself (league_manage.puzzle_plan.problem.*).
 */
enum LeaguePuzzlePlanProblemKind: string
{
    // Conflicts - something planned that cannot work as it is
    case Repeat = 'repeat';
    case OverCopies = 'over_copies';
    case NotInSet = 'not_in_set';
    // What does not fit - places without a puzzle and why
    case NoPuzzles = 'no_puzzles';
    case NightShort = 'night_short';
    case MoreNights = 'more_nights';
    case NothingLeft = 'nothing_left';
    // Teams the plan cannot place
    case NightUnknown = 'night_unknown';
    case NoDivision = 'no_division';
    case SecondNight = 'second_night';

    public function isConflict(): bool
    {
        return match ($this) {
            self::Repeat, self::OverCopies, self::NotInSet => true,
            default => false,
        };
    }
}
