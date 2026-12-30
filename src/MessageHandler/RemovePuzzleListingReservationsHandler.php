<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RemovePuzzleListingReservations;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\ListingReservation;
use SpeedPuzzling\Web\Services\SellSwap\SellerOffersLock;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Takes the reservation off every selected listing like the single one does (its conversations are told).
 */
#[AsMessageHandler]
readonly final class RemovePuzzleListingReservationsHandler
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
    public function __invoke(RemovePuzzleListingReservations $message): SelectedPuzzlesOutcome
    {
        $this->sellerOffersLock->lock([$message->playerId]);

        $player = $this->playerRepository->get($message->playerId);
        $puzzleIds = array_values(array_unique($message->puzzleIds));
        $selected = $this->sellSwapListItemRepository->findByPlayerAndPuzzles($player, $puzzleIds);
        // Two ticked puzzles of one box are one offer
        $items = $selected->chosen();
        $reserved = array_values(array_filter($items, static fn (SellSwapListItem $item): bool => $item->reserved));
        $this->listingReservation->release($reserved);

        return new SelectedPuzzlesOutcome(
            changed: count($reserved),
            alreadyThere: count($items) - count($reserved),
            skipped: count($puzzleIds) - $selected->countPuzzles(),
        );
    }
}
