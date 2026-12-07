<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PopularWindow;

/**
 * The week / month ranking as the page may show it now (after the read-time guard): at most 100 rows, the first 10
 * rendered, "Show more" appends from here. tags / offerCounts / difficultyData are keyed by puzzle id like
 * PuzzleSearch's own maps.
 */
readonly final class PopularPuzzlesList
{
    /**
     * @param list<PopularPuzzle> $entries
     * @param array<string, array<PuzzleTag>> $tags
     * @param array<string, int> $offerCounts
     * @param array<string, PuzzleDifficultyResult> $difficultyData
     */
    public function __construct(
        public PopularWindow $window,
        public DateTimeImmutable $computedAt,
        public array $entries,
        public array $tags,
        public array $offerCounts,
        public array $difficultyData,
    ) {
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /**
     * @return list<PopularPuzzle>
     */
    public function slice(int $offset, int $limit): array
    {
        return array_slice($this->entries, $offset, $limit);
    }

    /**
     * @return list<PuzzleOverview>
     */
    public function puzzles(): array
    {
        return array_map(static fn (PopularPuzzle $entry): PuzzleOverview => $entry->puzzle, $this->entries);
    }
}
