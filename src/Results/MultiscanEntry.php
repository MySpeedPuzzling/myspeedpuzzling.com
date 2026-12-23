<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One thing in the multiscan tray: a scanned puzzle (or a question about it), or a box with its puzzles, each ticked or
 * left out (docs/features/multi-box/README.md).
 */
readonly final class MultiscanEntry
{
    /**
     * @param MultiscanRow $row The row itself, or the first one of the box
     * @param list<MultiscanRow> $puzzles The rows of the box
     */
    public function __construct(
        public MultiscanRow $row,
        public null|PuzzleBoxView $box = null,
        public array $puzzles = [],
    ) {
    }

    public function count(): int
    {
        return count($this->puzzles);
    }

    public function ticked(): int
    {
        return count(array_filter($this->puzzles, static fn (MultiscanRow $row): bool => $row->isResolved()));
    }

    /**
     * What stands on the puzzle in a box of many ("7"), and the box's own word for it ("Day 7").
     */
    public function placeOf(MultiscanRow $row): null|PuzzleInBox
    {
        foreach ($this->box->puzzles ?? [] as $puzzle) {
            if ($puzzle->puzzleId === $row->puzzle?->puzzleId) {
                return $puzzle;
            }
        }

        return null;
    }
}
