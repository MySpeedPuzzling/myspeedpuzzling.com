<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What adding a whole box did: the puzzles it added and how many were there already.
 */
readonly final class WholeBoxAdded
{
    /**
     * @param list<string> $puzzleIds
     */
    public function __construct(
        public array $puzzleIds,
        public int $alreadyThere,
    ) {
    }

    public function count(): int
    {
        return count($this->puzzleIds);
    }
}
