<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * A loan of an organization at the moment it was recorded as returned: everything Undo puts back (docs/features/undo.md "The return
 * of a club's loan"). It waits in the session of whoever recorded it and never goes through the page - the borrower may be
 * private to them, and the note may name them.
 */
readonly final class ClubLoanAsItWas
{
    /**
     * @param list<string> $transferIds its hand-overs so far: they lose the loan when its row goes, and nothing else tells them apart
     */
    public function __construct(
        public string $loanId,
        public string $organizationId,
        public string $puzzleId,
        public null|string $collectionId,
        public null|string $holderId,
        public null|string $holderName,
        public DateTimeImmutable $lentAt,
        public null|string $notes,
        public array $transferIds,
        public string $returnTransferId,
        public string $returnedById,
    ) {
    }
}
