<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * Whose lines would be (RankingDryRun): the settlement, everybody's name, and the events the ranking would have twice.
 */
readonly final class RankingDryRunAnswer
{
    /**
     * @param array<string, string> $names person id => name - somebody new has an id of this answer only
     */
    public function __construct(
        public RankingSettled $settled,
        public array $names,
        public RankingDoublesFound $doubles,
    ) {
    }
}
