<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Statistics;

/**
 * The numbers at the top of the statistics page for one period - the same rules as PerCategoryStatistics (a relax
 * solve counts but has no time, an unfinished result is no solve but puzzled its pieces, a suspicious one counts nowhere)
 */
readonly final class StatisticsTotals
{
    public function __construct(
        public int $solves,
        public int $relaxSolves,
        public int $pieces,
        public int $seconds,
        public int $activeDays,
        public int $longestStreak,
        public int $distinctPuzzles,
    ) {
    }

    public function timedSolves(): int
    {
        return $this->solves - $this->relaxSolves;
    }
}
