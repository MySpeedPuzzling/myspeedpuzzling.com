<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * An open ask of the viewer for one puzzle on their wishlist (GetBorrowRequests::openOfAsker()): who was asked and
 * where it stands - waiting, or a yes waiting for the hand-over.
 */
final readonly class AskedBorrow
{
    public function __construct(
        public string $itemId,
        public string $requestId,
        public string $puzzleId,
        public null|string $ownerId,
        // An ask of an organization's collection (docs/features/collections/organization-collections.md O14): the
        // organization was asked - no team member is named, its team records the loan
        public null|string $organizationId,
        public null|string $organizationName,
        public null|string $organizationSlug,
        public null|string $ownerName,
        public null|string $ownerCode,
        public BorrowRequestItemStatus $status,
    ) {
    }

    public function ownerDisplayName(): string
    {
        if ($this->ownerCode === null) {
            return $this->organizationName ?? '';
        }

        return PlayerDisplayName::of($this->ownerName, $this->ownerCode);
    }

    public function isOrganizations(): bool
    {
        return $this->organizationId !== null;
    }
}
