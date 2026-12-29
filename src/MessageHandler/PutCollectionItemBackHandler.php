<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Events\PuzzlesAddedToCollection;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\PutCollectionItemBack;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class PutCollectionItemBackHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private CollectionRepository $collectionRepository,
        private CollectionItemRepository $collectionItemRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private IdLock $idLock,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CollectionNotFound the collection is gone since, or not the player's
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     */
    public function __invoke(PutCollectionItemBack $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $puzzle = $this->puzzleRepository->get($message->puzzleId);
        $this->secretPuzzleAccess->assertPuzzleWritableBy($puzzle, $message->playerId);
        $collection = $this->collectionRepository->getOwnedBy($message->collectionId, $player);

        if ($collection !== null) {
            // Somebody it is shared with may be adding the same puzzle right now (AddPuzzleToSharedCollectionHandler)
            $this->idLock->lockUntilCommit($collection->id);
        }

        if ($this->collectionItemRepository->findByCollectionPlayerAndPuzzle($collection, $player, $puzzle) !== null) {
            return;
        }

        $item = new CollectionItem(
            id: $this->freeId($message->collectionItemId),
            collection: $collection,
            player: $player,
            puzzle: $puzzle,
            comment: null,
            addedAt: min($message->addedAt, $this->clock->now()),
        );
        $item->goOnWaitingSince($message->openSince === null ? null : min($message->openSince, $this->clock->now()));

        // The constructor says "added": a wish would go and waiting lists would finish. Nothing was added here
        foreach ($item->popEvents() as $event) {
            if ($event instanceof PuzzlesAddedToCollection === false) {
                $item->recordThat($event);
            }
        }

        $this->collectionItemRepository->save($item);
    }

    /**
     * Its old id, for whoever remembers it (an import's Undo: DataImportRow::$collectionItemId) - a new one when it is taken.
     */
    private function freeId(string $id): UuidInterface
    {
        try {
            $this->collectionItemRepository->get($id);
        } catch (CollectionItemNotFound) {
            return Uuid::isValid($id) ? Uuid::fromString($id) : Uuid::uuid7();
        }

        return Uuid::uuid7();
    }
}
