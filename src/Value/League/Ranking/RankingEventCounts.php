<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * What counts as one competition of a ranking over time, when an event has several individual rounds (Jan, 2026-12-17).
 * Once = every solo round with a puzzle of its own is one competition; rounds of one event with the same puzzles (a
 * qualifier and its final) are one, with the best result (Jan, 2026-12-20 - GetRankingRounds::sqlCountKey()).
 */
enum RankingEventCounts: string
{
    // With the person's best result of it
    case Once = 'once';
    case EveryRound = 'every_round';
}
