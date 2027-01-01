<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PuzzleBoxPlace;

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
     * What stands in the tile of a box with many puzzles: "Day 7" and "7" are both 7, "Bag C" is C, a label with neither
     * gives way to its place in the box.
     */
    public function tileText(): string
    {
        if (preg_match('/\d+/', $this->label ?? '', $number) === 1) {
            return $number[0];
        }

        $letter = PuzzleBoxPlace::letterIn($this->label);

        // "Part I" in the first place is the first part, not the ninth bag
        return $letter === null || ($letter === 'I' && $this->number === 1) ? (string) $this->number : $letter;
    }
}
