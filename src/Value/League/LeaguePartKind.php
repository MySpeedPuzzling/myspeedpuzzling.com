<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * What a part of a league ranks (docs/features/leagues/side-tables.md, LeaguePart).
 */
enum LeaguePartKind: string
{
    /** every team of every division and side in one field */
    case Everybody = 'everybody';
    /** one side's nights, with the league's divisions and overall */
    case Side = 'side';
    /** the league's divisions across all sides - beside the table of everybody, while sides are not ranked on their own */
    case Divisions = 'divisions';
    /** the same in a league without divisions: its one table */
    case League = 'league';
}
