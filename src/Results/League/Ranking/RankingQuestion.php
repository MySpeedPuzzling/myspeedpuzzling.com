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
     * @param list<array{id: string, name: string, events: int, lastEvent: string, lastDay: string, country: null|string}> $candidates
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
    ) {
    }
}
