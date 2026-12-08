<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * One night of a league as LeagueDivisionPuzzles reads it: the league divisions it is mapped to over all its week rows
 * (regular and make-up; '' = a league without divisions) and its puzzles in the round's order.
 */
readonly final class LeagueNightPuzzles
{
    /**
     * @param list<string> $divisionIds
     * @param list<string> $puzzleIds
     */
    public function __construct(
        public string $roundId,
        public array $divisionIds,
        public array $puzzleIds,
    ) {
    }
}
