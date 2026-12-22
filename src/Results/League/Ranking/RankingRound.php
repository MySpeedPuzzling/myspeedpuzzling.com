<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * An individual round with published results in the ranking's home (GetRankingRounds). `day` = `Y-m-d` in the event's zone.
 */
readonly final class RankingRound
{
    public function __construct(
        public string $roundId,
        public string $roundName,
        public string $eventName,
        public string $day,
        public null|int $minutesLimit,
        public bool $leftOut,
        // What counts as one competition (GetRankingRounds::sqlCountKey()): the event and the round's puzzles
        public string $countKey = '',
    ) {
    }
}
