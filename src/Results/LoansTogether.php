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
     */
    public function __construct(
        public array $loanIds,
        public int $withNote,
    ) {
    }

    public function count(): int
    {
        return count($this->loanIds);
    }
}
