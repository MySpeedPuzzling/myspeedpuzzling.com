<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * Where a ranking stands, for its organiser (GetRankingToDo): what it is made of and what waits for an answer.
 */
readonly final class RankingToDo
{
    /**
     * @param int $waiting lines that count for nobody until the organiser says whose they are
     * @param int $toReview people joined by a name that turned out to be shared
     */
    public function __construct(
        public int $people,
        public int $lines,
        public int $rounds,
        public int $importedLines,
        public int $waiting,
        public int $toReview,
    ) {
    }

    public function questions(): int
    {
        return $this->waiting + $this->toReview;
    }
}
