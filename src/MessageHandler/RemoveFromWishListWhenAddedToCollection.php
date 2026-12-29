<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\PuzzlesAddedToCollection;
use SpeedPuzzling\Web\Repository\WishListItemRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveFromWishListWhenAddedToCollection
{
    public function __construct(
        private WishListItemRepository $wishListItemRepository,
    ) {
    }

    public function __invoke(PuzzlesAddedToCollection $event): void
    {
        // A list of puzzles the player does not (necessarily) have takes nothing off the wishlist
        if ($event->countsAsOwned === false) {
            return;
        }

        foreach ($this->wishListItemRepository->findByPlayerIdAndPuzzleIdsWithRemoveFlag($event->playerId, $event->puzzleIds) as $wishListItem) {
            $this->wishListItemRepository->delete($wishListItem);
        }
    }
}
