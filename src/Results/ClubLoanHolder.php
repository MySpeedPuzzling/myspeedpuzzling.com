<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Who has a puzzle an organization has lent out - for whoever may lend it (organization-collections.md O7, O20), the
 * same name as the "Lent to …" badge on the collection page.
 */
readonly final class ClubLoanHolder
{
    public function __construct(
        /** Null: somebody without an account, or not told */
        public null|string $playerId,
        /** Null: a librarian is not told - the loan is of another collection, or the borrower is private to them (O23) */
        public null|string $name,
        /** "Lend to player" hands the puzzle on - of a librarian only for the loans of their own collections */
        public bool $mayHandOver = true,
    ) {
    }

    public function is(string $playerId): bool
    {
        return $this->playerId === strtolower($playerId);
    }
}
