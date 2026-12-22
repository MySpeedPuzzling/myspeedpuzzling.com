<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * How a league's sides are ranked (docs/features/leagues/side-tables.md, `league.rules` `sideTables`):
 * - `together` (default): everybody of a division is one field, whatever their side - the sides only compare;
 * - `own`: every side is ranked on its own - its nights are its season, with the league's divisions, points and overall.
 */
enum LeagueSideTables: string
{
    case Together = 'together';
    case Own = 'own';
}
