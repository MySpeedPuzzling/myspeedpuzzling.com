<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;

final readonly class BorrowRequestItemOverview
{
    public function __construct(
        public string $itemId,
        public string $puzzleId,
        public string $puzzleName,
        public int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        public BorrowRequestItemStatus $status,
        // For the team of the organization asked, on the request's page alone (organization-collections.md O25)
        public null|ClubsBorrowAnswer $clubsAnswer = null,
        // The organization's collection to lend it from, once the club said yes
        public null|string $lendFromCollectionId = null,
    ) {
    }
}
