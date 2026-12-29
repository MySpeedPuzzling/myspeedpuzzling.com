<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The player's open loans of puzzles from one box between the same two people - they come back together
 * (docs/features/multi-box/README.md "As built: part 8"). Two at least.
 */
readonly final class LoansTogether
{
    /**
     * @param list<string> $loanIds
     * @param int $withNote How many of them have a note, which is deleted at the return
     * @param null|string $person Who has them, or whose they are - only when other puzzles of the box are with somebody else, then the line says whose come back
     */
    public function __construct(
        public array $loanIds,
        public int $withNote,
        public null|string $person = null,
    ) {
    }

    public function count(): int
    {
        return count($this->loanIds);
    }
}
