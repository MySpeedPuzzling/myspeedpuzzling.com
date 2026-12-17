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
     * @return list<string> the items finished by it - an import keeps them for its Undo
     */
    public function gotten(string $playerId, string $puzzleId): array
    {
        $items = $this->collectionItemRepository->findOnListsOfType(
            [$playerId],
            [$puzzleId],
            CollectionType::which(static fn (CollectionType $type): bool => $type->finishesWhenGotten()),
        );

        $finished = [];

        foreach ($items as $item) {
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
