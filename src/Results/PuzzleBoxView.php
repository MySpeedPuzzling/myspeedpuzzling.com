<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A box with several puzzles as anybody may see it: only puzzles that are not secret (GetPuzzleBoxes), so its numbers
 * never tell that one more is hidden.
 */
readonly final class PuzzleBoxView
{
    // Up to this many puzzles are pictures; more (an advent calendar) are numbers
    public const int MAX_PICTURES = 6;

    /**
     * @param list<PuzzleInBox> $puzzles The ones inside, in the order of the box
     * @param list<PuzzleInBox> $wholes "All of them as one picture"
     */
    public function __construct(
        public string $boxId,
        public string $name,
        public array $puzzles,
        public array $wholes,
    ) {
    }

    public function count(): int
    {
        return count($this->puzzles);
    }

    public function showsPictures(): bool
    {
        return $this->count() <= self::MAX_PICTURES;
    }

    public function columns(): int
    {
        return $this->count() > 5 ? 3 : max(1, $this->count());
    }

    /**
     * "2" of "2 of 4" - null for a puzzle that is not one of those inside.
     */
    public function numberOf(string $puzzleId): null|int
    {
        foreach ($this->puzzles as $puzzle) {
            if ($puzzle->puzzleId === $puzzleId) {
                return $puzzle->number;
            }
        }

        return null;
    }
}
