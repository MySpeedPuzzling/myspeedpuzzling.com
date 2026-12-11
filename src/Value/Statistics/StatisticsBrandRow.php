<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Statistics;

/**
 * A brand on the statistics page: its solves in the period, and whether the period had the player's first solve of it
 */
readonly final class StatisticsBrandRow
{
    public function __construct(
        public string $name,
        public int $solves,
        public bool $isNew,
    ) {
    }
}
