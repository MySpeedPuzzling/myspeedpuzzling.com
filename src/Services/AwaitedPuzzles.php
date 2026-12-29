<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Value\CollectionType;

/**
 * The player got a puzzle - it came into a collection of their own puzzles, whichever way: it is finished on every list
 * of theirs that waits for it (docs/features/collections/types-and-look.md "Done (To do, Ordered, Wishlist)").
 */
readonly final class AwaitedPuzzles
{
    public function __construct(
        private CollectionItemRepository $collectionItemRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     * @return list<string> the items finished by it - an import keeps them for its Undo
     */
    public function gotten(string $playerId, array $puzzleIds): array
    {
        $finished = [];

        foreach ($this->itemsWaitingToBeGotten($playerId, $puzzleIds) as $item) {
            if ($item->doneAt === null) {
                $item->finish($this->clock->now());
                $finished[] = $item->id->toString();
            }
        }

        return $finished;
    }

    /**
     * The puzzle an import brought is taken back: the lists wait for it again.
     */
    public function tookBack(mixed $itemIds, string $playerId): void
    {
        foreach (is_array($itemIds) ? $itemIds : [] as $itemId) {
            if (is_string($itemId) === false || Uuid::isValid($itemId) === false) {
                continue;
            }

            $item = $this->itemOf($itemId, $playerId);

            if ($item !== null && $item->doneAt !== null) {
                $item->openAgain($this->clock->now());
            }
        }
    }

    /**
     * What gotten() would finish now - read before an add whose Undo has to know (UndoPuzzleAddedToCollection).
     *
     * @return list<string>
     */
    public function waitingFor(string $playerId, string $puzzleId): array
    {
        $waiting = [];

        foreach ($this->itemsWaitingToBeGotten($playerId, [$puzzleId]) as $item) {
            if ($item->doneAt === null) {
                $waiting[] = $item->id->toString();
            }
        }

        return $waiting;
    }

    /**
     * The puzzle was added by one tap and taken back at once: the lists wait for it as if it had never come - since when they
     * did, unlike tookBack(). Only what arriving finished, never what a result did since.
     *
     * @param list<string> $itemIds
     */
    public function neverGotten(array $itemIds, string $playerId, string $puzzleId): void
    {
        foreach ($this->itemsWaitingToBeGotten($playerId, [$puzzleId]) as $item) {
            if ($item->doneAt !== null && $item->doneByResultId === null && in_array($item->id->toString(), $itemIds, true)) {
                $item->resultNoLongerFinishes();
            }
        }
    }

    /**
     * @param list<string> $puzzleIds
     * @return list<CollectionItem>
     */
    private function itemsWaitingToBeGotten(string $playerId, array $puzzleIds): array
    {
        return $this->collectionItemRepository->findOnListsOfType(
            [$playerId],
            $puzzleIds,
            CollectionType::which(static fn (CollectionType $type): bool => $type->finishesWhenGotten()),
        );
    }

    private function itemOf(string $itemId, string $playerId): null|CollectionItem
    {
        try {
            $item = $this->collectionItemRepository->get($itemId);
        } catch (CollectionItemNotFound) {
            return null;
        }

        return $item->player->id->toString() === $playerId ? $item : null;
    }
}
