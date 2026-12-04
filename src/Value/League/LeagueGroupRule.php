<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * How a side (league group) scores a week and the season (docs/features/leagues/README.md "Sides").
 */
enum LeagueGroupRule: string
{
    case AvgTopK = 'avg_top_k';
    case WeeksWon = 'weeks_won';
    case PointsSum = 'points_sum';
}
