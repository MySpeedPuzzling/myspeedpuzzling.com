<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One puzzle in the box strip of the puzzle page (GetPuzzleBoxes).
 */
readonly final class PuzzleInBox
{
    public function __construct(
        public string $puzzleId,
        public string $puzzleName,
        public null|string $puzzleImage,
        public int $piecesCount,
        public null|string $label,
        public bool $wholeAsOne,
        public int $number,
        public null|string $brandName = null,
    ) {
    }

    /**
     * What stands in the tile of a box with many puzzles: "Day 7" and "7" are both 7, a label without a number gives
     * way to its place in the box.
     */
    public function tileText(): string
    {
        return $this->label !== null && preg_match('/\d+/', $this->label, $number) === 1
            ? $number[0]
            : (string) $this->number;
    }
}
