<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * The puzzles a division (or the whole league, `divisionId` null) plays with, in letter order.
 */
final readonly class LeaguePuzzlePlanSet
{
    /**
     * @param array<string, LeaguePuzzlePlanPuzzle> $puzzles by puzzle id - those in the set
     * @param array<string, LeaguePuzzlePlanPuzzle> $others by puzzle id - on its nights or planned, not in the set
     */
    public function __construct(
        public null|string $divisionId,
        public null|string $name,
        public array $puzzles,
        public array $others,
    ) {
    }

    public function copiesPerNight(): int
    {
        return array_sum(array_map(static fn (LeaguePuzzlePlanPuzzle $puzzle): int => $puzzle->copies, $this->puzzles));
    }

    public function puzzle(string $puzzleId): null|LeaguePuzzlePlanPuzzle
    {
        return $this->puzzles[$puzzleId] ?? $this->others[$puzzleId] ?? null;
    }
}
