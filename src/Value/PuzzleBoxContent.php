<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Puzzle;

/**
 * A box as a moderator described it, checked (PuzzleBoxContents).
 */
readonly final class PuzzleBoxContent
{
    /**
     * @param list<PuzzleBoxPlace> $places In the order of the box
     * @param array<string, Puzzle> $puzzles By lower-case id - one for every place
     */
    public function __construct(
        public string $name,
        public array $places,
        public array $puzzles,
        public int $puzzlesCount,
        public EanList $eans,
    ) {
    }

    public function puzzleOf(PuzzleBoxPlace $place): Puzzle
    {
        return $this->puzzles[strtolower($place->puzzleId)];
    }
}
