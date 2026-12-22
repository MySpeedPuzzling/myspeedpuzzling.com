<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionLibrarian;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\AddCollectionLibrarian;
use SpeedPuzzling\Web\Repository\CollectionLibrarianRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AddCollectionLibrarianHandler
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private PlayerRepository $playerRepository,
        private CollectionLibrarianRepository $collectionLibrarianRepository,
        private CollectionAccess $collectionAccess,
        private IdLock $idLock,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Adding somebody twice does nothing. A block between the two is deliberately not checked: an admin-imposed block
     * must never be given away by an error (ShareCollectionWithHandler's rule).
     *
     * @throws CollectionNotFound the acting player is not on the team
     * @throws OrganizationCollectionNotPossible on the team already, or the list is full
     * @throws PlayerNotFound
     */
    public function __invoke(AddCollectionLibrarian $message): void
    {
        $collection = $this->collectionRepository->get($message->collectionId);
        // Detaching takes the same lock: no librarian is left on a collection that leaves the organization
        $this->idLock->lockUntilCommit(Uuid::fromString($message->collectionId));
        $this->collectionRepository->refresh($collection);
        $organizationId = $collection->organization?->id->toString();

        // The team alone chooses - a librarian does not
        if ($organizationId === null || $this->collectionAccess->isTeamNow($organizationId, $message->actingPlayerId) === false) {
            throw new CollectionNotFound();
        }

        $librarian = $this->playerRepository->get($message->librarianId);

        if ($this->collectionAccess->isTeamNow($organizationId, $librarian->id->toString())) {
            throw OrganizationCollectionNotPossible::onTeamAlready();
        }

        if ($this->collectionLibrarianRepository->findOne($collection, $librarian) !== null) {
            return;
        }

        if (count($this->collectionLibrarianRepository->findByCollection($collection)) >= CollectionLibrarian::MAX_PER_COLLECTION) {
            throw OrganizationCollectionNotPossible::tooManyLibrarians();
        }

        $this->collectionLibrarianRepository->save(new CollectionLibrarian(
            id: Uuid::uuid7(),
            collection: $collection,
            player: $librarian,
            addedAt: $this->clock->now(),
        ));
    }
}
