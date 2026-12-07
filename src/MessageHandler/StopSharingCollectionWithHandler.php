<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\StopSharingCollectionWith;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\CollectionViewerRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Takes a person off the people a collection is shared with. Never needs a membership: taking visibility away must
 * never be locked.
 */
#[AsMessageHandler]
readonly final class StopSharingCollectionWithHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private CollectionRepository $collectionRepository,
        private CollectionViewerRepository $collectionViewerRepository,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws CollectionNotFound
     */
    public function __invoke(StopSharingCollectionWith $message): void
    {
        $owner = $this->playerRepository->get($message->ownerId);
        $collection = $this->collectionRepository->getOwnedBy($message->collectionId, $owner);
        $viewer = $this->playerRepository->get($message->viewerId);

        $collectionViewer = $this->collectionViewerRepository->findOne($owner, $collection, $viewer);

        if ($collectionViewer === null) {
            return;
        }

        $this->collectionViewerRepository->delete($collectionViewer);
    }
}
