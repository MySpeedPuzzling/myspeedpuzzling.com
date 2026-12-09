<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Message\MarkPuzzlesSolved;

/**
 * One "Mark as solved" writes at most MarkPuzzlesSolved::MAX_PUZZLES results - refused before anything is written.
 */
final class TooManyPuzzlesToMarkSolved extends \Exception
{
    public function __construct(
        public readonly int $count,
    ) {
        parent::__construct(sprintf('Too many puzzles to mark as solved at once: %d (at most %d)', $count, MarkPuzzlesSolved::MAX_PUZZLES));
    }
}
