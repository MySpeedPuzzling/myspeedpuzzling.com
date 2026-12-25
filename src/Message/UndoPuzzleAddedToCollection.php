<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;

/**
 * Undo of the one tap that added a puzzle to a collection: the item goes, and what the add did on its own is taken back - the
 * wish it removed (RemoveFromWishListWhenAddedToCollection) and the lists it finished (FinishAwaitedWhenAddedToCollection).
 */
readonly final class UndoPuzzleAddedToCollection
{
    /**
     * @param list<string> $awaitedItemIds the items the add finished on Ordered and To do lists
     * @param null|DateTimeImmutable $wishedAt when the wish the add took away was made, null = it took none
     */
    public function __construct(
        public string $playerId,
        public string $puzzleId,
        public string $collectionItemId,
        public array $awaitedItemIds,
        public null|DateTimeImmutable $wishedAt,
        // The wish's id, so it comes back as the same one
        public null|string $wishListItemId = null,
    ) {
    }
}
