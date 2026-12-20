<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * A person of the ranking: `place` null = not ranked yet, `toGo` events short of the minimum. `total` in hundredths;
 * `counted` of the `played` events in the period make it.
 */
readonly final class RankingRow
{
    public function __construct(
        public string $personId,
        public null|int $place,
        public int $total,
        public int $played,
        public int $counted,
        public int $toGo,
    ) {
    }
}
