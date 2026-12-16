<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * A finished month of a player (GetPlayerMonthRecap): its solves from the first to the last, and what an unfinished result
 * adds to the totals without being a solve.
 */
readonly final class MonthRecap
{
    /**
     * @param list<MonthRecapSolve> $solves
     */
    public function __construct(
        public DateTimeImmutable $month,
        public array $solves,
        public int $pieces,
        public int $seconds,
        public int $brands,
    ) {
    }
}
