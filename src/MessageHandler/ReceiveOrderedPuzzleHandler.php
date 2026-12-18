<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\NotPossibleOnThisList;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Message\ReceiveOrderedPuzzle;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ReceiveOrderedPuzzleHandler
{
    public function __construct(
        private CollectionItemRepository $collectionItemRepository,
        private CollectionRepository $collectionRepository,
        private AddPuzzleToCollectionHandler $addPuzzleToCollection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CollectionItemNotFound somebody else's item is not there at all
     * @throws NotPossibleOnThisList
     * @throws CollectionNotFound the target is not the player's own
     */
    public function __invoke(ReceiveOrderedPuzzle $message): void
    {
        $item = $this->collectionItemRepository->get($message->collectionItemId);

        if ($item->player->id->toString() !== $message->playerId) {
            throw new CollectionItemNotFound();
        }

        if ($item->collection?->type->canArrive() !== true) {
            throw new NotPossibleOnThisList();
        }

        $target = $this->collectionRepository->getOwnedBy($message->targetCollectionId, $item->player);

        if (OwnedCollectionItem::in($target?->type, $target?->organization !== null) === false) {
            throw new NotPossibleOnThisList();
        }

        // Into the player's own puzzles like any other puzzle they add
        ($this->addPuzzleToCollection)(new AddPuzzleToCollection(
            playerId: $message->playerId,
            puzzleId: $item->puzzle->id->toString(),
            collectionId: $message->targetCollectionId,
            comment: null,
        ));

        // The add finishes every ordered item of the puzzle (FinishAwaitedWhenAddedToCollection) - but a puzzle that was
        // in the collection already is not added, and this one has arrived all the same
        if ($item->doneAt === null) {
            $item->finish($this->clock->now());
        }
    }
}
