<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Unlisted;

/**
 * What came of a new puzzle and its solve, both kept for the player alone from the add form (AddFormWhoSees::saveSolved()).
 */
readonly final class UnlistedPuzzleSolved
{
    public function __construct(
        public string $unlistedPuzzleId,
        public UnlistedSolveOutcome $outcome,
        /** Outcome Matched: the puzzle of the database they matched it with, which takes the solve */
        public null|string $matchedPuzzleName = null,
        /** The form was sent again with another name, and the first puzzle is still there */
        public null|string $stillThereName = null,
    ) {
    }
}
