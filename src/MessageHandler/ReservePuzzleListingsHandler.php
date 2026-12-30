<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ReservePuzzleListings;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\ListingReservation;
use SpeedPuzzling\Web\Services\SellSwap\SellerOffersLock;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reserves every selected listing for nobody named, telling its conversations like a single reservation does.
 * Listings reserved already keep their reservation (and whom it is for).
 */
#[AsMessageHandler]
readonly final class ReservePuzzleListingsHandler
{
    public function __construct(
        private SellerOffersLock $sellerOffersLock,
        private PlayerRepository $playerRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private ListingReservation $listingReservation,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(ReservePuzzleListings $message): SelectedPuzzlesOutcome
    {
        $this->sellerOffersLock->lock([$message->playerId]);

        $player = $this->playerRepository->get($message->playerId);
        $puzzleIds = array_values(array_unique($message->puzzleIds));
        $selected = $this->sellSwapListItemRepository->findByPlayerAndPuzzles($player, $puzzleIds);
        // Two ticked puzzles of one box are one offer
        $items = $selected->chosen();
        $free = array_values(array_filter($items, static fn (SellSwapListItem $item): bool => $item->reserved === false));
        $this->listingReservation->reserve($free, null);

        return new SelectedPuzzlesOutcome(
            changed: count($free),
            alreadyThere: count($items) - count($free),
            skipped: count($puzzleIds) - $selected->countPuzzles(),
        );
    }
}
