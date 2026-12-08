<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeagueDivisionPuzzleSource;

/**
 * What LeagueDivisionPuzzles decided for one division and one puzzle of the season: the automatic decision
 * (`automatic` = Night or Results, null = not shown), the organiser's choice (null = automatic) and whether the puzzle
 * is "not assigned yet" here (a shared night's puzzle no division shows and this division has no choice for).
 */
readonly final class LeagueDivisionPuzzleDecision
{
    public function __construct(
        public null|LeagueDivisionPuzzleSource $automatic,
        public null|bool $choice,
        public bool $notAssigned = false,
    ) {
    }

    public function shown(): bool
    {
        return $this->choice ?? $this->automatic !== null;
    }

    public function source(): null|LeagueDivisionPuzzleSource
    {
        if ($this->choice !== null) {
            return $this->choice ? LeagueDivisionPuzzleSource::Choice : null;
        }

        return $this->automatic;
    }
}
