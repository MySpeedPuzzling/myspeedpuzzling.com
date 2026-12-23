<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A puzzle lent from an organization's collection, still out and taken off the collection since
 * (GetOrganizationCollectionLoans::takenOffWhileOut()).
 */
readonly final class ClubLoanOffTheList
{
    public function __construct(
        public string $loanId,
        public string $puzzleId,
        public string $puzzleName,
        public int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        /** Null: private to the librarian who looks (O23) */
        public null|string $borrowerName,
    ) {
    }
}
