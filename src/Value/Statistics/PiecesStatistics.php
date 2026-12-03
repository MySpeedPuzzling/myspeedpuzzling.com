<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Statistics;

/**
 * One puzzle size on the statistics page: every solve of the size ($count, relax solves included), and the fastest and
 * average time from its timed solves only - null when the size has relax solves only.
 */
readonly final class PiecesStatistics
{
    public int $relaxCount;

    public function __construct(
        public int $pieces,
        public int $count,
        public int $timedCount,
        public null|int $fastestTime,
        public null|int $averageTime,
    ) {
        $this->relaxCount = $count - $timedCount;
    }
}
