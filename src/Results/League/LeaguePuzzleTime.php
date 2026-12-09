<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Results\StandingRoundScore;

/**
 * A team's result on a puzzle in a division, for the fastest teams per puzzle (LeagueDivisionPuzzles::topTimes()):
 * `nightOrder` = the night's place in the season (earlier first on equal times).
 */
readonly final class LeaguePuzzleTime
{
    public function __construct(
        public string $divisionId,
        public string $puzzleId,
        public string $entrantId,
        public StandingRoundScore $score,
        public int $nightOrder,
    ) {
    }
}
