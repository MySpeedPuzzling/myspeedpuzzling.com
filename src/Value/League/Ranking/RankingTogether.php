<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * How the events that count make a person's number: added up, or their average per event.
 */
enum RankingTogether: string
{
    case Sum = 'sum';
    case Average = 'average';
}
