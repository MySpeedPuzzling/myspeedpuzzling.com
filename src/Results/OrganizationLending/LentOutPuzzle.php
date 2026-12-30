<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\OrganizationLending;

use SpeedPuzzling\Web\Results\ClubLoan;

/**
 * One puzzle an organization has lent out, as the tab "Lent out" of its page "Lending" lists it
 * (GetOrganizationCollectionLoans::everyOpen()). Everything about the puzzle null = a competition keeps it secret from the viewer.
 */
readonly final class LentOutPuzzle
{
    public function __construct(
        public ClubLoan $loan,
        public null|string $puzzleName,
        public null|int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        /** The stored search keys of the puzzle, nothing for one that is not named */
        public string $searchLines,
        /** The collection to hand it on from: the puzzle is in it and the viewer looks after it. Null: it can only come back */
        public null|string $passOnFromCollectionId,
        /** Whole days it is out, null on the first one */
        public null|int $days,
    ) {
    }
}
