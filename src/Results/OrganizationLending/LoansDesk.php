<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\OrganizationLending;

use SpeedPuzzling\Web\Results\OrganizationCollectionLink;

/**
 * What the viewer may record of an organization's loans: all of them on its team, else those of the collections they look after
 * (Services\OrganizationCollections\LoansDeskAccess).
 */
readonly final class LoansDesk
{
    /**
     * @param list<OrganizationCollectionLink> $collections the organization's, of a librarian only their own
     */
    public function __construct(
        public string $playerId,
        /** Null for the team; a librarian is told less (O23) */
        public null|string $librarianId,
        public array $collections,
    ) {
    }

    public function isTeam(): bool
    {
        return $this->librarianId === null;
    }

    public function collectionOf(string $collectionId): null|OrganizationCollectionLink
    {
        return array_find($this->collections, static fn (OrganizationCollectionLink $collection): bool => $collection->id === strtolower($collectionId));
    }
}
