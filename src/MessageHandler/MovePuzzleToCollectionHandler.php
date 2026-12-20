<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\MovePuzzleToCollection;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\CollectionItemRows;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class MovePuzzleToCollectionHandler
{
    public function __construct(
        private CollectionItemRepository $collectionItemRepository,
        private CollectionRepository $collectionRepository,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private ClockInterface $clock,
        private IdLock $idLock,
        private CollectionItemRows $collectionItemRows,
    ) {
    }

    /**
     * @throws CollectionNotFound
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     */
    public function __invoke(MovePuzzleToCollection $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $puzzle = $this->puzzleRepository->get($message->puzzleId);

        // Both collections must be the player's own - the form field is free text, so any id can arrive here
        $sourceCollection = $this->collectionRepository->getOwnedBy($message->sourceCollectionId, $player);
        $targetCollection = $this->collectionRepository->getOwnedBy($message->targetCollectionId, $player);

        // Somebody it is shared with may be adding one of the puzzles right now (AddPuzzleToSharedCollectionHandler)
        if ($targetCollection !== null) {
            $this->idLock->lockUntilCommit($targetCollection->id);
        }

        $sourceItem = $this->collectionItemRepository->findByCollectionPlayerAndPuzzle($sourceCollection, $player, $puzzle);
        $existingTargetItem = $this->collectionItemRepository->findByCollectionPlayerAndPuzzle($targetCollection, $player, $puzzle);

        if ($existingTargetItem !== null) {
            // Already in the target: it only leaves the source, the comment goes to the target item
            if ($sourceItem !== null && $sourceItem !== $existingTargetItem) {
                // The owner's own fields of the leaving item fill the gaps of the one that stays, which keeps the larger
                // number of copies and takes the leaving item's photos (docs/features/custom-fields.md "Collection
                // items", docs/features/collections/home-collection/README.md) - before the leaving item is deleted
                $this->collectionItemRows->becomeOne([[$existingTargetItem, $sourceItem]]);
                $this->collectionItemRepository->delete($sourceItem);
            }

            if ($message->comment !== null) {
                $existingTargetItem->changeComment($message->comment);
            }

            // Finished in the target and wanted there once more
            if ($existingTargetItem->isOpen() === false) {
                $existingTargetItem->openAgain($this->clock->now());
            }

            return;
        }

        if ($sourceItem !== null) {
            // Moving is not re-adding: the item keeps its id and added date
            $sourceItem->moveTo($targetCollection, $this->clock->now());
            $sourceItem->changeComment($message->comment);

            return;
        }

        // Nothing to move: this adds the puzzle - a secret competition puzzle takes nothing personal before its
        // reveal, from anybody (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertPuzzleWritableBy($puzzle, $message->playerId);

        // Create new item in target collection
        $collectionItem = new CollectionItem(
            id: Uuid::uuid7(),
            collection: $targetCollection,
            player: $player,
            puzzle: $puzzle,
            comment: $message->comment,
            addedAt: $this->clock->now(),
        );

        $this->collectionItemRepository->save($collectionItem);
    }
}
