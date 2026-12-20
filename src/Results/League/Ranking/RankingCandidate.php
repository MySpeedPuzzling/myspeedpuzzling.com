<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * Somebody a line on "Who is who?" may belong to, by the organiser's own lists (GetRankingQuestions) - their name, place and
 * points are the table's (RankingView::find()).
 */
readonly final class RankingCandidate
{
    /**
     * @param list<array{name: string, day: string}> $events the newest first
     * @param array<string, true> $eventKeys
     * @param array<string, true> $nameKeys
     */
    public function __construct(
        public string $personId,
        public null|string $country,
        public array $events,
        public array $eventKeys,
        public array $nameKeys,
    ) {
    }
}
