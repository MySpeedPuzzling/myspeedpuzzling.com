<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;

/**
 * Puts puzzles into one of the player's collections, one or thousands with the same two statements before the save. Whoever
 * calls it has checked the player, the collection and the puzzles (SecretPuzzleAccess).
 */
readonly final class PuzzlesIntoCollection
{
    public function __construct(
        private CollectionItemRepository $collectionItemRepository,
        private ClockInterface $clock,
        private IdLock $idLock,
    ) {
    }

    /**
     * @param null|Collection $collection the player's own, null = the system collection
     * @param array<Puzzle> $puzzles
     */
    public function add(Player $player, null|Collection $collection, array $puzzles, null|string $comment): void
    {
        if ($collection !== null) {
            // Somebody it is shared with may be adding the same puzzle right now (AddPuzzleToSharedCollectionHandler)
            $this->idLock->lockUntilCommit($collection->id);
        }

        $items = $this->collectionItemRepository->findByCollectionPlayerAndPuzzles(
            $collection,
            $player,
            array_map(static fn (Puzzle $puzzle): string => $puzzle->id->toString(), array_values($puzzles)),
        );

        foreach ($puzzles as $puzzle) {
            $existingItem = $items[$puzzle->id->toString()] ?? null;

            if ($existingItem !== null) {
                // Already exists, just update comment if provided
                if ($comment !== null) {
                    $existingItem->changeComment($comment);
                }

                // Finished on this list and wanted there once more ("Done" in docs/features/collections/types-and-look.md)
                if ($existingItem->isOpen() === false) {
                    $existingItem->openAgain($this->clock->now());
                }

                continue;
            }

            $item = new CollectionItem(
                id: Uuid::uuid7(),
                collection: $collection,
                player: $player,
                puzzle: $puzzle,
                comment: $comment,
                addedAt: $this->clock->now(),
            );

            $this->collectionItemRepository->save($item);
            // The same puzzle twice is one item
            $items[$puzzle->id->toString()] = $item;
        }
    }
}
