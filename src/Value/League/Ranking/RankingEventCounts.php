<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * What counts as one event of a ranking over time, when an event has several individual rounds (Jan, 2026-12-17).
 */
enum RankingEventCounts: string
{
    // With the person's best result of it
    case Once = 'once';
    case EveryRound = 'every_round';
}
