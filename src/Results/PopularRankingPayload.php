<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PopularChipKind;
use SpeedPuzzling\Web\Value\PopularWindow;

/**
 * The cached ranking of one window (`popular_puzzles_v2_week` / `_month`), fully hydrated like All time's `initial_puzzles_v7`.
 * Never rendered as it is: PopularPuzzles reads it through the read-time guard into a PopularPuzzlesList. The event
 * chip and the chip below it are kept apart, so a row whose event turned private falls back to its next chip.
 * A new shape = a new key version (Redis is shared across blue-green).
 */
readonly final class PopularRankingPayload
{
    /**
     * @param list<array{puzzleId: string, players: int, results: int}> $rows
     * @param array<string, PuzzleOverview> $overviews
     * @param array<string, PopularEvent> $eventChips puzzle id => its event
     * @param array<string, PopularChipKind> $otherChips puzzle id => trending / new this week / new
     * @param array<string, array<PuzzleTag>> $tags
     * @param array<string, int> $offerCounts
     * @param array<string, PuzzleDifficultyResult> $difficultyData
     */
    public function __construct(
        public PopularWindow $window,
        public DateTimeImmutable $computedAt,
        public array $rows,
        public array $overviews,
        public array $eventChips,
        public array $otherChips,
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
        return array_map(static fn (array $row): string => $row['puzzleId'], $this->rows);
    }

    /**
     * @return list<PopularEvent>
     */
    public function events(): array
    {
        return array_values($this->eventChips);
    }
}
