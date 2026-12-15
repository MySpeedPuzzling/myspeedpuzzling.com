<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One solve with its base prediction (v7's of a first try, v11's of a repeat) - what v12 is fitted on, learns the player's
 * record from and is evaluated with.
 */
readonly final class OwnRecordRow
{
    public function __construct(
        public string $player,
        public float $solved,
        public float $tracked,
        public int $seconds,
        public int $predicted,
        public int $low80,
        public int $low50,
        public int $high50,
        public int $high80,
        public PiecesGroup $group,
        // Days since the player's last solve of the puzzle - null = a first try
        public null|int $gapDays = null,
        // A first try's: how many solvers the puzzle's difficulty rested on, and the difficulty
        public null|int $solvers = null,
        public null|float $difficulty = null,
    ) {
    }
}
