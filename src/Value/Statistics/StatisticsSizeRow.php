<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Statistics;

/**
 * A puzzle size on the statistics page: every solve of it (relax ones included) and, from the timed ones of the
 * scope's times type (StatisticsScope::timesType()), the best and average time - null when there is no such time
 */
readonly final class StatisticsSizeRow
{
    public function __construct(
        public int $pieces,
        public int $solves,
        public int $timedSolves,
        public int $relaxSolves,
        public null|int $bestTime,
        public null|int $averageTime,
    ) {
    }

    public function piecesTotal(): int
    {
        return $this->pieces * $this->solves;
    }
}
