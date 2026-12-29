<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\SellSwap;

use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\ListingPhotos\ListingPhotosGoing;
use SpeedPuzzling\Web\Services\ListingRequest\ListingRequestCloser;
use SpeedPuzzling\Web\Services\SystemMessageSender;
use SpeedPuzzling\Web\Value\SystemMessageType;

/**
 * The seller takes offers off their list without a sale - "Remove", one or many, and the offers of single puzzles a box
 * replaces (OfferBoxHandler): requests close and who asked is told, the public photos go, the chats stay.
 */
readonly final class OffersLeaveList
{
    public function __construct(
        private ListingRequestCloser $listingRequestCloser,
        private ListingPhotosGoing $listingPhotosGoing,
        private ConversationRepository $conversationRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private SystemMessageSender $systemMessageSender,
    ) {
    }

    /**
     * It flushes in between: refuse whatever there is to refuse before.
     *
     * @param list<SellSwapListItem> $offers
     */
    public function remove(array $offers): void
    {
        if ($offers === []) {
            return;
        }

        $this->listingRequestCloser->listingsGoing($offers);
        $this->listingPhotosGoing->listingsGoing($offers);

        // Every conversation is told before any listing is deleted: the sender flushes, and a flush must not meet a
        // conversation whose listing an earlier step already deleted
        $this->systemMessageSender->sendAboutListings($offers, SystemMessageType::ListingRemoved);

        // The chats about them stay; their link goes before a later flush of this request meets the deleted listing
        foreach ($this->conversationRepository->findAllByListItems($offers) as $conversation) {
            $conversation->listingLeft();
        }

        foreach ($offers as $offer) {
            $this->sellSwapListItemRepository->delete($offer);
        }
    }
}
