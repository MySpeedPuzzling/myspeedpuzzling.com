<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ChangeCollectionViewerLevel;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\CollectionViewerRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * What a chosen person may do with one of the owner's custom collections. The level is kept while the collection is
 * public or private and while the owner has no membership, like the list of people itself - it counts for nothing then
 * (CollectionAccess).
 */
#[AsMessageHandler]
readonly final class ChangeCollectionViewerLevelHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private CollectionRepository $collectionRepository,
        private CollectionViewerRepository $collectionViewerRepository,
    ) {
    }

    /**
     * Somebody who was taken off the list meanwhile is not put back.
     *
     * @throws PlayerNotFound
     * @throws CollectionNotFound
     */
    public function __invoke(ChangeCollectionViewerLevel $message): void
    {
        $owner = $this->playerRepository->get($message->ownerId);
        $collection = $this->collectionRepository->getOwnedBy($message->collectionId, $owner);
        $viewer = $this->playerRepository->get($message->viewerId);

        $this->collectionViewerRepository->findOne($owner, $collection, $viewer)?->changeLevel($message->level);
    }
}
