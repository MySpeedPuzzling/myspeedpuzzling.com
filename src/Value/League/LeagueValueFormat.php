<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * The unit of a league number (J20, review #2) - a closed fact, so pages, JSON, embed and API v1 format any scoring
 * mode, side rule or award line generically, without a `match` on a strategy key.
 */
enum LeagueValueFormat: string
{
    // A duration in whole seconds (time modes, time awards) - shown as h:mm:ss
    case Seconds = 'seconds';
    // Whole points (points modes, side rules adding points)
    case Points = 'points';
    // Hundredths of a percent: 10000 = 100 % (percent_of_best, percent_of_median, vs expected)
    case BasisPoints = 'basis_points';
    // A plain count (weeks won, weeks played)
    case Count = 'count';
    // Hundredths of a unit, e.g. pieces per minute × 100 (most improved)
    case Hundredths = 'hundredths';
}
