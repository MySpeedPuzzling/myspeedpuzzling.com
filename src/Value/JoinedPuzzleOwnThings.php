<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What the player finds on the puzzle after "Yes, the same" joined two into one - the message names it.
 */
readonly final class JoinedPuzzleOwnThings
{
    public function __construct(
        public int $results,
        public bool $inCollection,
    ) {
    }
}
