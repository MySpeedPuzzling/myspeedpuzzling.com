<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Statistics;

/**
 * "How you puzzled": out of the period's solves, how many were 1st tries, unboxed, at events, relax, with a photo
 */
readonly final class StatisticsMix
{
    public function __construct(
        public int $solves,
        public int $firstTries,
        public int $unboxed,
        public int $atEvents,
        public int $relax,
        public int $withPhoto,
    ) {
    }

    public function percentOf(int $count): int
    {
        return $this->solves > 0 ? (int) round($count / $this->solves * 100) : 0;
    }
}
