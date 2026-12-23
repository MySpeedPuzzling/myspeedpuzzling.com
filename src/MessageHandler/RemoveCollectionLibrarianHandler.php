<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\RemoveCollectionLibrarian;
use SpeedPuzzling\Web\Repository\CollectionLibrarianRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveCollectionLibrarianHandler
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private CollectionLibrarianRepository $collectionLibrarianRepository,
        private CollectionAccess $collectionAccess,
    ) {
    }

    /**
     * @throws CollectionNotFound not on the team, or no such librarian of this very collection (any more)
     */
    public function __invoke(RemoveCollectionLibrarian $message): void
    {
        $collection = $this->collectionRepository->get($message->collectionId);
        $organizationId = $collection->organization?->id->toString();

        if ($organizationId === null || $this->collectionAccess->isTeamNow($organizationId, $message->actingPlayerId) === false) {
            throw new CollectionNotFound();
        }

        $librarian = $this->collectionLibrarianRepository->findInCollection($collection, $message->collectionLibrarianId);

        if ($librarian === null) {
            throw new CollectionNotFound();
        }

        $this->collectionLibrarianRepository->delete($librarian);
    }
}
