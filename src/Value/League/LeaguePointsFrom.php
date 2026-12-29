<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * Whose place brings the points of a date in a league with divisions (docs/features/leagues/moving-divisions.md Part 7,
 * `league.rules` `pointsFrom`):
 * - `division` (default): the place among the results of the same division;
 * - `whole_round`: the place among everybody who played that date, whatever their division. The points replace the
 *   division's, every table and rule after them stays.
 */
enum LeaguePointsFrom: string
{
    case Division = 'division';
    case WholeRound = 'whole_round';
}
