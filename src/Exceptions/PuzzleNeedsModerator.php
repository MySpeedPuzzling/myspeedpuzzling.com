<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Exception;

/**
 * The player who added a puzzle may not merge it into the older one themselves (JustAddedPuzzle) - a moderator decides.
 */
final class PuzzleNeedsModerator extends Exception
{
    /**
     * @param list<string> $reasons
     */
    public function __construct(
        readonly public array $reasons,
    ) {
        parent::__construct('A moderator decides about these puzzles: ' . implode(', ', $reasons));
    }
}
