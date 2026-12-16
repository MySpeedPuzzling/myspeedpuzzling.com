<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * Where a team's place in the puzzle plan stands (docs/features/leagues/puzzle-plan.md "A place on the plan").
 */
enum LeaguePuzzlePlanCellState: string
{
    // The night has not started: planned freely
    case Upcoming = 'upcoming';
    // The night started and the team has no result yet: the plan stays, "Shuffle" leaves it alone
    case Waiting = 'waiting';
    // The team has a result (or its puzzle is recorded): a fact, never changed here
    case Played = 'played';
    // It did not start, or the night's results are in and it has none: the puzzle is kept for a make-up
    case Missed = 'missed';

    public function isFact(): bool
    {
        return $this === self::Played;
    }

    /**
     * Uses a copy on that night's tables.
     */
    public function isOnTheNight(): bool
    {
        return $this !== self::Missed;
    }
}
