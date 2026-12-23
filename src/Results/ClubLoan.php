<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * A puzzle an organization has lent out, as its card on the organization's collection tells it to whoever may record the
 * return (organization-collections.md O7, O24) - never to a member or a guest, they read "Lent out right now" at most.
 */
readonly final class ClubLoan
{
    public function __construct(
        public string $loanId,
        public string $puzzleId,
        /** A librarian records only the loans of their collections (O23) - of any other they are told nothing below */
        public bool $mayRecord,
        /** Null: a librarian is not told - see above, or the borrower is private to them */
        public null|string $borrowerName,
        /** When this borrower got it - a puzzle passed on starts again */
        public null|DateTimeImmutable $since,
        public null|string $note,
    ) {
    }
}
