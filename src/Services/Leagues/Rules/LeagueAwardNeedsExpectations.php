<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

/**
 * An award line that reads the puzzles' expected times (`LeagueRoundCell::$expectedSeconds`, Q1): LeagueReader loads
 * them (GetLeaguePuzzleExpectations, one statement) only when an award that is on implements this - never by its key.
 */
interface LeagueAwardNeedsExpectations
{
}
