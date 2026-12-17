<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * A person whose events were put together by the name alone, and the name has turned out to be of two people
 * (GetRankingQuestions::toReview()).
 */
readonly final class RankingReview
{
    /**
     * @param list<array{name: string, day: string}> $events the oldest first
     */
    public function __construct(
        public string $personId,
        public string $name,
        public array $events,
    ) {
    }
}
