<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OrganizationCollections;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Repository\CollectionLibrarianRepository;

/**
 * When a librarian stops being one without anybody taking them off (docs/features/collections/organization-collections.md
 * O23). Runs inside a handler's transaction.
 */
readonly final class CollectionLibrarians
{
    public function __construct(
        private CollectionLibrarianRepository $collectionLibrarianRepository,
    ) {
    }

    /**
     * Somebody who joins the team has every right already. Their rows go now - kept, they would give rights back the
     * day the person leaves the team. **Every handler that adds somebody to an organization's team calls this after it.**
     */
    public function teamChanged(Organization $organization): void
    {
        foreach ($this->collectionLibrarianRepository->findByOrganization($organization) as $librarian) {
            if ($organization->isOnTeam($librarian->player)) {
                $this->collectionLibrarianRepository->delete($librarian);
            }
        }
    }

    /**
     * The collection joins or leaves an organization: librarians are that organization's choice
     */
    public function dropAllOf(Collection $collection): void
    {
        foreach ($this->collectionLibrarianRepository->findByCollection($collection) as $librarian) {
            $this->collectionLibrarianRepository->delete($librarian);
        }
    }
}
