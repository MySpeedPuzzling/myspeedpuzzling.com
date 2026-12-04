<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * What a counted week a team did not play in is worth (docs/features/leagues/README.md "Missed week").
 */
enum LeagueMissedWeek: string
{
    case NotCounted = 'not_counted';
    case WorstOfWeek = 'worst_of_week';
    case TimeLimit = 'time_limit';
}
