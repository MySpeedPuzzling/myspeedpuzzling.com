<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

use SpeedPuzzling\Web\Value\League\Ranking\RankingWait;

/**
 * "Who is who?": a line that waits, why, and the people it may be - the most likely one first (GetRankingQuestions).
 */
readonly final class RankingQuestion
{
    /**
     * @param list<RankingCandidate> $candidates
     * @param null|string $mostLikely a person id - only when the country tells them apart
     */
    public function __construct(
        public string $lineId,
        public string $name,
        public string $eventName,
        public string $day,
        public null|int $place,
        public null|int $fieldSize,
        public null|string $country,
        public RankingWait $wait,
        public array $candidates,
        public null|string $mostLikely,
    ) {
    }
}
