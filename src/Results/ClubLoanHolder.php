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
        /** What "Who borrows it?" takes for them: `#CODE`, or the name of somebody without an account. Null like the name */
        public null|string $value,
        /** "Pass on" - of a librarian only for the loans of their own collections */
        public bool $mayHandOver,
        /**
         * This loan with this borrower: another one after every lend, pass and return. It names nobody, a form carries it to say
         * what it was drawn with (ClubLoanSeen)
         */
        public string $state,
    ) {
    }

    public function is(string $playerId): bool
    {
        return $this->playerId === strtolower($playerId);
    }

    /**
     * A suggestion of the lend window that is them: whoever has the puzzle is not who gets it next.
     */
    public function isValue(string $value): bool
    {
        return $this->value !== null && mb_strtolower($this->value) === mb_strtolower($value);
    }
}
