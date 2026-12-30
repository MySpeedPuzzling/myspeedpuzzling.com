<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OrganizationCollections;

use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Results\OrganizationCollectionLink;
use SpeedPuzzling\Web\Results\OrganizationDetail;
use SpeedPuzzling\Web\Results\OrganizationLending\LoansDesk;
use SpeedPuzzling\Web\Services\CollectionAccess;

/**
 * Who opens the list of what an organization has lent out: its team, and whoever looks after one of its collections - for that
 * one alone (organization-collections.md O23, O27). For everybody else, admins too, the page is not there.
 */
readonly final class LoansDeskAccess
{
    public function __construct(
        private CollectionAccess $collectionAccess,
    ) {
    }

    /**
     * @throws OrganizationNotFound
     */
    public function of(OrganizationDetail $organization): LoansDesk
    {
        $viewerId = $this->collectionAccess->viewerId();

        if ($viewerId === null) {
            throw new OrganizationNotFound();
        }

        if ($this->collectionAccess->isTeam($organization->id)) {
            return new LoansDesk($viewerId, null, $organization->collections);
        }

        $lookedAfter = array_values(array_filter(
            $organization->collections,
            fn (OrganizationCollectionLink $collection): bool => $this->collectionAccess->isLibrarian($collection->id, $organization->id),
        ));

        return $lookedAfter !== [] ? new LoansDesk($viewerId, $viewerId, $lookedAfter) : throw new OrganizationNotFound();
    }
}
