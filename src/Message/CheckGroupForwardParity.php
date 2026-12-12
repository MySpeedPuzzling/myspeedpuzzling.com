<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Read-only checks of the pair/team forward path (Group\GroupForwardParity): parity with what the next daily run would
 * store, and/or the estimates of the most active pairs on their unsolved puzzles with the statement's time. Handled
 * synchronously by `myspeedpuzzling:check-group-forward-parity`.
 */
readonly final class CheckGroupForwardParity
{
    public function __construct(
        public bool $parity = true,
        public bool $population = false,
        // Line-ups with a result in the last this many days are probed
        public int $days = 60,
        public int $maxLineUps = 400,
        public int $populationLineUps = 20,
        public int $puzzlesPerLineUp = 200,
    ) {
    }
}
