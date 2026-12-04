<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * How a week turns into a value and the weeks into a total (docs/features/leagues/README.md "Scoring").
 */
enum LeagueScoring: string
{
    case TotalTime = 'total_time';
    case AverageTime = 'average_time';
    case PointsFieldSize = 'points_field_size';
    case PointsTable = 'points_table';
    case PercentOfBest = 'percent_of_best';
}
