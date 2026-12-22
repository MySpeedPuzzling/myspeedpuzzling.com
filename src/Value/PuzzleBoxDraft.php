<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A box as PuzzleBoxDrafter prepares it from the names of its puzzles - the moderator only fixes what is wrong.
 */
readonly final class PuzzleBoxDraft
{
    /**
     * @param string $name Empty when the names have nothing in common
     * @param list<PuzzleBoxPlace> $places In the order of the box
     */
    public function __construct(
        public string $name,
        public array $places,
        public int $puzzlesCount,
    ) {
    }
}
