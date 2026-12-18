<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

readonly final class RankingTable
{
    /**
     * @param list<RankingRow> $ranked by place
     * @param list<RankingRow> $notRanked with at least one event in the period, the fewest events to go first
     */
    public function __construct(
        public array $ranked,
        public array $notRanked,
    ) {
    }
}
