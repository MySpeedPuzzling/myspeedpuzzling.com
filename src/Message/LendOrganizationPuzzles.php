<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\ClubLoanSeen;

/**
 * A member of an organization's team lends puzzles of the organization's collections to somebody
 * (docs/features/collections/organization-collections.md O7): a club loan, owned by the organization. A puzzle the
 * club has lent out already changes its holder (a pass), as a member's own lend does - except to the acting player
 * themselves: borrowing never takes a puzzle from whoever has it (O20).
 */
readonly final class LendOrganizationPuzzles
{
    /**
     * @param list<string> $puzzleIds
     * @param list<ClubLoanSeen> $seen what the sender saw of these puzzles; one that changed since refuses the whole save
     */
    public function __construct(
        public string $actingPlayerId,
        public string $organizationId,
        public array $puzzleIds,
        public null|string $borrowerPlayerId = null,
        public null|string $borrowerName = null,
        public null|string $notes = null,
        public array $seen = [],
    ) {
    }
}
