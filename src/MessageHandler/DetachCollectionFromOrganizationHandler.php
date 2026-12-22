<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\Message\DetachCollectionFromOrganization;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Repository\CollectionLibrarianRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\LentPuzzleRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/collections/organization-collections.md: the team gives the collection back to its holder - their own
 * puzzles again. The club's open loans of puzzles that only this collection held go back with it (O8); refused while
 * the holder lends one of those puzzles personally too.
 */
#[AsMessageHandler]
readonly final class DetachCollectionFromOrganizationHandler
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private LentPuzzleRepository $lentPuzzleRepository,
        private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        private CollectionAccess $collectionAccess,
        private CollectionLibrarianRepository $collectionLibrarianRepository,
        private IdLock $idLock,
    ) {
    }

    /**
     * @throws CollectionNotFound
     * @throws OrganizationCollectionNotPossible
     */
    public function __invoke(DetachCollectionFromOrganization $message): void
    {
        $collection = $this->collectionRepository->get($message->collectionId);
        $organization = $collection->organization;

        if ($organization === null) {
            throw OrganizationCollectionNotPossible::notAttached();
        }

        if ($this->collectionAccess->isTeamNow($organization->id->toString(), $message->playerId) === false) {
            throw new CollectionNotFound();
        }

        $this->idLock->lockUntilCommit(Uuid::fromString($message->collectionId));

        $collectionId = $collection->id->toString();
        $organizationId = $organization->id->toString();

        if ($this->getOrganizationCollectionLoans->blockingDetach($collectionId, $organizationId, $collection->player->id->toString()) > 0) {
            throw OrganizationCollectionNotPossible::loansCanNotGoBack();
        }

        foreach ($this->getOrganizationCollectionLoans->movingOnDetach($collectionId, $organizationId) as $loanId) {
            $this->lentPuzzleRepository->get($loanId)->becomeThePlayers($collection->player);
        }

        // Librarians are the organization's: the keeper's own collection has none (O23)
        foreach ($this->collectionLibrarianRepository->findByCollection($collection) as $librarian) {
            $this->collectionLibrarianRepository->delete($librarian);
        }

        $collection->detach();
    }
}
