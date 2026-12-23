<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A puzzle lent from an organization's collection, still out and taken off the collection since
 * (GetOrganizationCollectionLoans::takenOffWhileOut()). All null = a competition keeps the puzzle secret from the viewer by now.
 */
readonly final class ClubLoanOffTheList
{
    public function __construct(
        public ClubLoan $loan,
        public null|string $puzzleName,
        public null|int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
    ) {
    }
}
