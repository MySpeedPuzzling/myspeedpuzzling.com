<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionViewer;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\PutCollectionViewerBack;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\CollectionViewerRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\PeopleWhoComeBack;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Undo on "Who can see <collection>" (docs/features/undo.md "People"): what the person might do comes back with them.
 */
#[AsMessageHandler]
readonly final class PutCollectionViewerBackHandler
{
    public function __construct(
        private CollectionViewerRepository $collectionViewerRepository,
        private CollectionRepository $collectionRepository,
        private PlayerRepository $playerRepository,
        private PeopleWhoComeBack $peopleWhoComeBack,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CollectionNotFound the collection is gone since, or not the owner's
     * @throws PlayerNotFound
     * @throws CanNotBePutBack
     */
    public function __invoke(PutCollectionViewerBack $message): void
    {
        $owner = $this->playerRepository->get($message->ownerId);
        $collection = $this->collectionRepository->getOwnedBy($message->collectionId, $owner);
        $viewer = $this->playerRepository->get($message->viewerId);

        // Undo tapped twice, or added again somewhere else: they keep what they may do now
        if ($this->collectionViewerRepository->findOne($owner, $collection, $viewer) !== null) {
            return;
        }

        if (
            $owner->id->equals($viewer->id)
            || $this->peopleWhoComeBack->toCollection($message->ownerId, $message->collectionId, $message->viewerId) === false
            || $this->collectionViewerRepository->countOf($owner, $collection) >= CollectionViewer::MAX_PER_COLLECTION
        ) {
            throw new CanNotBePutBack();
        }

        $collectionViewer = new CollectionViewer(
            id: Uuid::uuid7(),
            owner: $owner,
            collection: $collection,
            viewer: $viewer,
            addedAt: min($message->addedAt, $this->clock->now()),
        );

        if ($collection !== null) {
            $collectionViewer->changeLevel($message->level);
        }

        $this->collectionViewerRepository->save($collectionViewer);
    }
}
