<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * All time's first page as the starting view may show it now (after the read-time guard) - the most-solved rows with
 * their maps keyed by puzzle id like PuzzleSearch's own
 */
readonly final class PopularAllTimeList
{
    /**
     * @param list<PuzzleOverview> $puzzles
     * @param array<string, array<PuzzleTag>> $tags
     * @param array<string, int> $offerCounts
     * @param array<string, PuzzleDifficultyResult> $difficultyData
     */
    public function __construct(
        public array $puzzles,
        public array $tags,
        public array $offerCounts,
        public array $difficultyData,
    ) {
    }

    /**
     * @return list<string>
     */
    public function puzzleIds(): array
    {
        return array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $this->puzzles);
    }
}
