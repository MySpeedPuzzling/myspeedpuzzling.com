<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * The events a ranking has from two sources (RankingDoubles).
 */
readonly final class RankingDoublesFound
{
    /**
     * @param array<array-key, array{string, int}> $doubles line key => the key its event shares with another line of the
     *     person, and the rank - the lowest one counts
     * @param array<string, RankingPairFound> $pairs RankingPairFound::key() => pair
     */
    public function __construct(
        public array $doubles,
        public array $pairs,
    ) {
    }
}
