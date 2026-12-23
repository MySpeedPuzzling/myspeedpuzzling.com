<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One box to pick a puzzle from. Goes to the browser as JSON.
 */
readonly final class ScannedBoxChoice
{
    /**
     * @param string $count "4 puzzles"
     * @param bool $pictures False = numbers (an advent calendar)
     * @param list<ScannedBoxTile> $puzzles
     * @param list<ScannedBoxTile> $wholes All of them as one picture
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $count,
        public bool $pictures,
        public array $puzzles,
        public array $wholes,
    ) {
    }
}
