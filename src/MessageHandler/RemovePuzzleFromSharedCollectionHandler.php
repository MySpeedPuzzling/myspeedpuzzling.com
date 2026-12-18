<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Exceptions\CollectionChangeNotAllowed;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OnlyOwnerRemovesPuzzle;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\RemovePuzzleFromSharedCollection;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\CopyPhotoRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Value\CollectionLevel;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemovePuzzleFromSharedCollectionHandler
{
    public function __construct(
        private CollectionItemRepository $collectionItemRepository,
        private CollectionRepository $collectionRepository,
        private PuzzleRepository $puzzleRepository,
        private CopyPhotoRepository $copyPhotoRepository,
        private CollectionAccess $collectionAccess,
        private IdLock $idLock,
    ) {
    }

    /**
     * A puzzle that is not on the list any more - or that the owner has under Done, which looks the same to everybody
     * else - is nothing to do.
     *
     * @throws CollectionNotFound not shared with the player (any more)
     * @throws CollectionChangeNotAllowed
     * @throws OnlyOwnerRemovesPuzzle
     * @throws PuzzleNotFound
     */
    public function __invoke(RemovePuzzleFromSharedCollection $message): void
    {
        if (Uuid::isValid($message->collectionId) === false) {
            throw new CollectionNotFound();
        }

        $this->idLock->lockUntilCommit(Uuid::fromString($message->collectionId));

        $level = $this->collectionAccess->levelNow($message->collectionId, $message->playerId) ?? throw new CollectionNotFound();

        if ($level === CollectionLevel::See) {
            throw new CollectionChangeNotAllowed();
        }

        $collection = $this->collectionRepository->get($message->collectionId);
        $item = $this->collectionItemRepository->findByCollectionPlayerAndPuzzle($collection, $collection->player, $this->puzzleRepository->get($message->puzzleId));

        if ($item === null || $item->isOpen() === false) {
            return;
        }

        if ($level->removes($item->addedBy?->id->toString() === strtolower($message->playerId)) === false) {
            throw new CollectionChangeNotAllowed();
        }

        // It was the owner's before somebody added it once more: they get their Done back
        if ($item->earlierDoneAt !== null && $collection->type->keepsDone()) {
            $item->goBackToDone();

            return;
        }

        if ($this->onlyOwnerRemoves($item, $level)) {
            throw new OnlyOwnerRemovesPuzzle();
        }

        $this->collectionItemRepository->delete($item);
    }

    /**
     * THE place that says when a puzzle comes off by its owner's hand only: it holds something private of theirs -
     * photos of the copy, their own fields - which would go with it, and which the person removing cannot even see. At
     * every level, also for a puzzle that person added; read now, so what the owner added a moment ago counts.
     */
    private function onlyOwnerRemoves(CollectionItem $item, CollectionLevel $level): bool
    {
        return $item->customValues()->isEmpty() === false
            || $this->copyPhotoRepository->ofCollectionItems([$item]) !== []
            // The list keeps no Done section any more, so the owner's item cannot go back there
            || ($item->earlierDoneAt !== null && $level !== CollectionLevel::Manage);
    }
}
