<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ModerationAction;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\AdminRemoveListing;
use SpeedPuzzling\Web\Repository\ConversationReportRepository;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\ModerationActionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\SellSwap\SellerOffersLock;
use SpeedPuzzling\Web\Value\ModerationActionType;
use SpeedPuzzling\Web\Services\ListingPhotos\ListingPhotosGoing;
use SpeedPuzzling\Web\Services\ListingRequest\ListingRequestCloser;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AdminRemoveListingHandler
{
    public function __construct(
        private SellerOffersLock $sellerOffersLock,
        private ListingRequestCloser $listingRequestCloser,
        private ListingPhotosGoing $listingPhotosGoing,
        private ConversationRepository $conversationRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private PlayerRepository $playerRepository,
        private ModerationActionRepository $moderationActionRepository,
        private ConversationReportRepository $conversationReportRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws SellSwapListItemNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(AdminRemoveListing $message): void
    {
        // The offer's owner, not the admin: whose offers change
        $sellerId = $this->sellSwapListItemRepository->sellerIdOf($message->sellSwapListItemId) ?? throw new SellSwapListItemNotFound();
        $this->sellerOffersLock->lock([$sellerId]);

        $item = $this->sellSwapListItemRepository->getAsStoredNow($message->sellSwapListItemId);
        $admin = $this->playerRepository->get($message->adminId);

        $report = null;
        if ($message->reportId !== null) {
            $report = $this->conversationReportRepository->get($message->reportId);
        }

        $action = new ModerationAction(
            id: Uuid::uuid7(),
            targetPlayer: $item->player,
            admin: $admin,
            actionType: ModerationActionType::ListingRemoved,
            performedAt: $this->clock->now(),
            report: $report,
            reason: $message->reason,
        );

        $this->moderationActionRepository->save($action);
        $this->listingRequestCloser->listingsGoing([$item]);
        $this->listingPhotosGoing->listingsGoing([$item]);
        // The chats about it stay; their link goes before a later flush of this request meets the deleted listing
        foreach ($this->conversationRepository->findAllByListItems([$item]) as $conversation) {
            $conversation->listingLeft();
        }

        $this->sellSwapListItemRepository->delete($item);
    }
}
