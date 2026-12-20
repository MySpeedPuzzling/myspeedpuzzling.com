<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Exceptions\CollectionChangeNotAllowed;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\AddPuzzleToSharedCollection;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The item is the owner's in everything (their wishlist, their Ordered list, their library) - the person adding is only
 * remembered on it. They write no comment: that is the owner's word on their own puzzle.
 */
#[AsMessageHandler]
readonly final class AddPuzzleToSharedCollectionHandler
{
    public function __construct(
        private CollectionItemRepository $collectionItemRepository,
        private CollectionRepository $collectionRepository,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private CollectionAccess $collectionAccess,
        private IdLock $idLock,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CollectionNotFound not shared with the player (any more)
     * @throws CollectionChangeNotAllowed
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     */
    public function __invoke(AddPuzzleToSharedCollection $message): void
    {
        if (Uuid::isValid($message->collectionId) === false) {
            throw new CollectionNotFound();
        }

        // Two people adding the same puzzle at once: the second one finds it there
        $this->idLock->lockUntilCommit(Uuid::fromString($message->collectionId));

        $level = $this->collectionAccess->levelNow($message->collectionId, $message->playerId) ?? throw new CollectionNotFound();

        if ($level->adds() === false) {
            throw new CollectionChangeNotAllowed();
        }

        $player = $this->playerRepository->get($message->playerId);
        $puzzle = $this->puzzleRepository->get($message->puzzleId);
        $this->secretPuzzleAccess->assertPuzzleWritableBy($puzzle, $message->playerId);

        $collection = $this->collectionRepository->get($message->collectionId);
        $existing = $this->collectionItemRepository->findByCollectionPlayerAndPuzzle($collection, $collection->player, $puzzle);

        if ($existing !== null) {
            // Finished by the owner, which nobody else is told: it comes onto the list like any other puzzle
            if ($existing->isOpen() === false) {
                $existing->openedAgainBy($player, $this->clock->now());
            }

            return;
        }

        $item = new CollectionItem(
            id: Uuid::uuid7(),
            collection: $collection,
            player: $collection->player,
            puzzle: $puzzle,
            comment: null,
            addedAt: $this->clock->now(),
        );
        // The holder adding to an organization's collection adds their own as anybody else does - no "Added by" then
        if ($collection->player->id->equals($player->id) === false) {
            $item->markAddedBy($player);
        }

        $this->collectionItemRepository->save($item);
    }
}
