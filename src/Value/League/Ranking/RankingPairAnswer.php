<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * What the organiser says about an event that a ranking has from two sources (LeagueRankingEventPair).
 */
enum RankingPairAnswer: string
{
    // One event: its published results count, of two lists the newer one - as it is until somebody answers
    case Same = 'same';
    // One event, and the points of the list count instead of the published results
    case Brought = 'brought';
    // Two events, both count
    case Both = 'both';
}
