<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * How equal totals are ordered before they share a place.
 */
enum LeagueTieBreak: string
{
    case None = 'none';
    case BestWeek = 'best_week';
}
