<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\PuzzlesBorrowed;
use SpeedPuzzling\Web\Repository\WishListItemRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveFromWishListWhenBorrowed
{
    public function __construct(
        private WishListItemRepository $wishListItemRepository,
    ) {
    }

    public function __invoke(PuzzlesBorrowed $event): void
    {
        foreach ($this->wishListItemRepository->findByPlayerIdAndPuzzleIdsWithRemoveFlag($event->borrowerPlayerId, $event->puzzleIds) as $wishListItem) {
            $this->wishListItemRepository->delete($wishListItem);
        }
    }
}
