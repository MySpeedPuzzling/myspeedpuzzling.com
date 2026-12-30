<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\RemoveListingReservation;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\ListingReservation;
use SpeedPuzzling\Web\Services\SellSwap\SellerOffersLock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveListingReservationHandler
{
    public function __construct(
        private SellerOffersLock $sellerOffersLock,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private ListingReservation $listingReservation,
    ) {
    }

    /**
     * @throws SellSwapListItemNotFound
     */
    public function __invoke(RemoveListingReservation $message): void
    {
        $this->sellerOffersLock->lock([$message->playerId]);

        $item = $this->sellSwapListItemRepository->getAsStoredNow($message->sellSwapListItemId);

        if ($item->player->id->toString() !== $message->playerId) {
            throw new SellSwapListItemNotFound();
        }

        if ($item->reserved === false) {
            return;
        }

        $this->listingReservation->release([$item]);
    }
}
