<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;

/**
 * One puzzle of a borrow request. Without id, name, pieces, brand and picture (isSecret()) while a competition keeps the puzzle
 * secret from the viewer: the request stays, which puzzle it is does not.
 */
final readonly class BorrowRequestItemOverview
{
    public function __construct(
        public string $itemId,
        public null|string $puzzleId,
        public null|string $puzzleName,
        public null|int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        public BorrowRequestItemStatus $status,
        // For the team of the organization asked, on the request's page alone (organization-collections.md O25)
        public null|ClubsBorrowAnswer $clubsAnswer = null,
        // The organization's collection to lend it from, once the club said yes
        public null|string $lendFromCollectionId = null,
        // The organization has lent it to somebody right now: first it comes back
        public bool $isLentOut = false,
        // The asker was told that the librarians of the collection read it too (O30)
        public bool $librariansRead = false,
    ) {
    }

    public function isSecret(): bool
    {
        return $this->puzzleId === null;
    }
}
