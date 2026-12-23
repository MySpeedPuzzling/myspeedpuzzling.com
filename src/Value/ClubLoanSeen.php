<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a lend window was drawn with: the organization's loan of the puzzle at that moment (ClubLoanHolder::$state), or
 * null for a puzzle at home. Saved later, it says whether somebody lent, returned or passed the puzzle on meanwhile
 * (organization-collections.md O24).
 */
readonly final class ClubLoanSeen
{
    public function __construct(
        public string $puzzleId,
        public null|string $state,
    ) {
    }
}
