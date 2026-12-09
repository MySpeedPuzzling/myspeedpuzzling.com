<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeagueDivisionPuzzleSource;

/**
 * A puzzle a division shows under "Puzzles this season", why (`source`) and - publicly, with the league's top-times
 * setting on - its fastest teams of the division (team ids of LeagueView::$teams only).
 */
readonly final class LeagueDivisionPuzzle
{
    /**
     * @param list<LeaguePuzzleTopTime> $topTimes
     */
    public function __construct(
        public string $puzzleId,
        public LeagueDivisionPuzzleSource $source,
        public array $topTimes = [],
    ) {
    }
}
