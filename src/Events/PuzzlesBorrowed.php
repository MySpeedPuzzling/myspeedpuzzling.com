<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Events;

/**
 * A registered player borrowed puzzles - one, or all of one save together.
 */
readonly final class PuzzlesBorrowed
{
    public function __construct(
        public string $borrowerPlayerId,
        /** @var non-empty-list<string> */
        public array $puzzleIds,
    ) {
    }
}
