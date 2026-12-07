<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionViewer;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\CollectionViewersLimitReached;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ShareCollectionWith;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\CollectionViewerRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Adds a person to the people a collection is shared with (docs/features/collections/home-collection/sharing.md).
 * Whether the collection is shared right now does not matter: the list is kept while it is public or private.
 */
#[AsMessageHandler]
readonly final class ShareCollectionWithHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private CollectionRepository $collectionRepository,
        private CollectionViewerRepository $collectionViewerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Adding yourself and adding somebody twice do nothing. A block between the two is deliberately not checked: an
     * admin-imposed block must never be given away by an error - the row is stored and CollectionAccess ignores it
     * for as long as any block exists (the private profile allow list's rule).
     *
     * @throws PlayerNotFound
     * @throws CollectionNotFound
     * @throws CollectionViewersLimitReached
     */
    public function __invoke(ShareCollectionWith $message): void
    {
        $owner = $this->playerRepository->get($message->ownerId);
        $collection = $this->collectionRepository->getOwnedBy($message->collectionId, $owner);
        $viewer = $this->playerRepository->get($message->viewerId);

        if ($owner->id->equals($viewer->id)) {
            return;
        }

        if ($this->collectionViewerRepository->findOne($owner, $collection, $viewer) !== null) {
            return;
        }

        if ($this->collectionViewerRepository->countOf($owner, $collection) >= CollectionViewer::MAX_PER_COLLECTION) {
            throw new CollectionViewersLimitReached();
        }

        $this->collectionViewerRepository->save(new CollectionViewer(
            id: Uuid::uuid7(),
            owner: $owner,
            collection: $collection,
            viewer: $viewer,
            addedAt: $this->clock->now(),
        ));
    }
}
