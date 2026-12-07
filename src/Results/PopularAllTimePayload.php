<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * The cached first page of All time on the puzzle database's starting view (`initial_puzzles_v7`): the most solved
 * puzzles under the popular view's hard rule (SearchPuzzle `startingView`), fully hydrated. Never rendered as it is:
 * PopularPuzzles reads it through the read-time guard into a PopularAllTimeList. A new shape = a new key version (Redis
 * is shared across blue-green).
 */
readonly final class PopularAllTimePayload
{
    /**
     * @param list<PuzzleOverview> $puzzles
     * @param array<string, array<PuzzleTag>> $tags
     * @param array<string, int> $offerCounts
     * @param array<string, PuzzleDifficultyResult> $difficultyData
     */
    public function __construct(
        public DateTimeImmutable $computedAt,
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
