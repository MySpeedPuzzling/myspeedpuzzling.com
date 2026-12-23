<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\StopLookingAfterCollection;
use SpeedPuzzling\Web\Repository\CollectionLibrarianRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class StopLookingAfterCollectionHandler
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private PlayerRepository $playerRepository,
        private CollectionLibrarianRepository $collectionLibrarianRepository,
    ) {
    }

    /**
     * @throws CollectionNotFound no librarian of this collection (any more)
     * @throws PlayerNotFound
     */
    public function __invoke(StopLookingAfterCollection $message): void
    {
        $librarian = $this->collectionLibrarianRepository->findOne(
            $this->collectionRepository->get($message->collectionId),
            $this->playerRepository->get($message->playerId),
        );

        if ($librarian === null) {
            throw new CollectionNotFound();
        }

        $this->collectionLibrarianRepository->delete($librarian);
    }
}
