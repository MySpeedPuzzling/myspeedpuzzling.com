<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * Whether a line of points counts now, and if not, why - every line stays on the page with its reason.
 */
enum RankingLineStatus: string
{
    case Counted = 'counted';
    // A line that stands for several events, of which only some are among the best N
    case PartlyCounted = 'partly_counted';
    case OlderThanPeriod = 'older_than_period';
    case NotAmongBest = 'not_among_best';
    // Another round of the same event was better, and an event counts once
    case OtherRound = 'other_round';
    // The same event from another source counts (RankingDoubles)
    case ResultsCount = 'results_count';
    case BroughtCounts = 'brought_counts';
    case NewerListCounts = 'newer_list_counts';

    public function adds(): bool
    {
        return $this === self::Counted || $this === self::PartlyCounted;
    }
}
