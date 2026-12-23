<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RemoveCollectionLibrarian;
use SpeedPuzzling\Web\Repository\CollectionLibrarianRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveCollectionLibrarianHandler
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private PlayerRepository $playerRepository,
        private CollectionLibrarianRepository $collectionLibrarianRepository,
        private CollectionAccess $collectionAccess,
    ) {
    }

    /**
     * Somebody who is no librarian (any more): nothing to do.
     *
     * @throws CollectionNotFound neither on the team nor the librarian themselves
     * @throws PlayerNotFound
     */
    public function __invoke(RemoveCollectionLibrarian $message): void
    {
        $collection = $this->collectionRepository->get($message->collectionId);
        $librarian = $this->playerRepository->get($message->librarianId);
        $organizationId = $collection->organization?->id->toString();
        $themselves = strtolower($message->actingPlayerId) === $librarian->id->toString();

        if (
            $organizationId === null
            || ($themselves === false && $this->collectionAccess->isTeamNow($organizationId, $message->actingPlayerId) === false)
        ) {
            throw new CollectionNotFound();
        }

        $row = $this->collectionLibrarianRepository->findOne($collection, $librarian);

        if ($row !== null) {
            $this->collectionLibrarianRepository->delete($row);
        }
    }
}
