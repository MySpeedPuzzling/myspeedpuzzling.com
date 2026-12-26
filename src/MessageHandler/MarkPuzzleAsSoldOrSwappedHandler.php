<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Entity\SoldSwappedItem;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Message\MarkPuzzleAsSoldOrSwapped;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Repository\SoldSwappedItemRepository;
use SpeedPuzzling\Web\Results\PreviouslyOwned\SaleAtHome;
use SpeedPuzzling\Web\Services\ListingPhotos\ListingPhotosGoing;
use SpeedPuzzling\Web\Services\PreviouslyOwned\SoldCopyLeavesHome;
use SpeedPuzzling\Web\Services\SystemMessageSender;
use SpeedPuzzling\Web\Value\HowPuzzleLeft;
use SpeedPuzzling\Web\Value\SystemMessageType;
use SpeedPuzzling\Web\Services\ListingRequest\ListingRequestCloser;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class MarkPuzzleAsSoldOrSwappedHandler
{
    public function __construct(
        private ListingRequestCloser $listingRequestCloser,
        private ListingPhotosGoing $listingPhotosGoing,
        private ConversationRepository $conversationRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private SoldSwappedItemRepository $soldSwappedItemRepository,
        private SoldCopyLeavesHome $soldCopyLeavesHome,
        private PlayerRepository $playerRepository,
        private SystemMessageSender $systemMessageSender,
        private ClockInterface $clock,
        private CollectionRepository $collectionRepository,
        private AddPuzzleToCollectionHandler $addPuzzleToCollection,
    ) {
    }

    /**
     * @throws SellSwapListItemNotFound
     */
    public function __invoke(MarkPuzzleAsSoldOrSwapped $message): SaleAtHome
    {
        $item = $this->sellSwapListItemRepository->get($message->sellSwapListItemId);

        // Verify ownership
        if ($item->player->id->toString() !== $message->playerId) {
            throw new SellSwapListItemNotFound();
        }

        // Parse buyer input using #code pattern
        $buyerPlayer = null;
        $buyerName = null;

        if ($message->buyerInput !== null && $message->buyerInput !== '') {
            $buyerData = $this->parseBuyerInput($message->buyerInput);
            $buyerPlayer = $buyerData['player'];
            $buyerName = $buyerData['name'];
        }

        // Asks for the listing close before it goes: sold to the buyer who asked (named, or nobody named while it was
        // reserved for them), unavailable for everybody else - a name typed by hand is somebody else
        $this->listingRequestCloser->listingsGoing([$item], isSale: $buyerName === null, soldTo: $buyerPlayer);
        $sale = $this->recordSale($item, $buyerPlayer, $buyerName);

        $puzzleId = $item->puzzle->id->toString();
        $soldList = $message->soldListId === null ? null : $this->soldListOf($item->player, $message->soldListId);

        $atHome = $this->removeEverywhere(
            $item,
            $sale,
            HowPuzzleLeft::fromListing($item->listingType, $message->howForBoth),
            $message->keepInCollection,
        );

        if ($soldList !== null) {
            ($this->addPuzzleToCollection)(new AddPuzzleToCollection(
                playerId: $message->playerId,
                puzzleId: $puzzleId,
                collectionId: $soldList->id->toString(),
                comment: null,
            ));
        }

        return $atHome;
    }

    /**
     * Nothing is refused over it - the sale is what matters: a list deleted, or turned into another type, while the
     * dialog was open simply does not get the puzzle.
     */
    private function soldListOf(Player $seller, string $soldListId): null|Collection
    {
        try {
            $collection = $this->collectionRepository->getOwnedBy($soldListId, $seller);
        } catch (CollectionNotFound) {
            return null;
        }

        return $collection?->type->takesSoldPuzzles() === true ? $collection : null;
    }

    /**
     * The sold/swapped history row and the conversations' system message. Kept apart from removeEverywhere() for the
     * batch (MarkPuzzlesAsSoldOrSwappedHandler): the message sender flushes, and a flush must not meet a conversation
     * whose listing an earlier step of the same batch already deleted.
     */
    public function recordSale(SellSwapListItem $item, null|Player $buyerPlayer, null|string $buyerName): SoldSwappedItem
    {
        // Create history record (TransactionCompleted domain event is dispatched from entity after flush). The listing is
        // deleted below: its price (at this moment) with the list's currency, when it was listed and its condition live on in the sale (AI-92)
        $soldSwappedItem = new SoldSwappedItem(
            Uuid::uuid7(),
            $item->player,
            $item->puzzle,
            $buyerPlayer,
            $buyerName,
            $item->listingType,
            $item->price,
            $this->clock->now(),
            listedAt: $item->addedAt,
            condition: $item->condition,
            currency: $item->price !== null ? $item->player->sellSwapListSettings?->shownCurrency() : null,
        );

        $this->soldSwappedItemRepository->save($soldSwappedItem);

        // Send system messages BEFORE deleting the item (deletion nullifies FK on conversations)
        $this->systemMessageSender->sendToAllConversations(
            $item,
            SystemMessageType::ListingSold,
            $buyerPlayer?->id,
        );

        return $soldSwappedItem;
    }

    /**
     * The listing leaves the sell/swap list with its public photos; what happens at home - one copy less, the puzzle
     * gone into "Previously owned", or nothing - is SoldCopyLeavesHome's (call it after recordSale(), whose sender
     * flushes).
     */
    public function removeEverywhere(
        SellSwapListItem $item,
        SoldSwappedItem $sale,
        HowPuzzleLeft $how,
        bool $keepInCollection = false,
    ): SaleAtHome {
        // The chats about it stay; their link goes before a later flush of this request meets the deleted listing
        foreach ($this->conversationRepository->findAllByListItem($item) as $conversation) {
            $conversation->listingLeft();
        }

        $this->listingPhotosGoing->listingsGoing([$item]);
        $this->sellSwapListItemRepository->delete($item);

        return $this->soldCopyLeavesHome->afterSale($sale, $how, $keepInCollection);
    }

    /**
     * Parse buyer input - if starts with # it's a player code lookup, otherwise it's free text name.
     *
     * @return array{player: null|Player, name: null|string}
     */
    private function parseBuyerInput(string $buyerInput): array
    {
        $isRegisteredPlayer = str_starts_with($buyerInput, '#');
        $buyerInput = trim($buyerInput, "# \t\n\r\0");

        if ($buyerInput === '') {
            return ['player' => null, 'name' => null];
        }

        try {
            if ($isRegisteredPlayer) {
                $player = $this->playerRepository->getByCode($buyerInput);
                return ['player' => $player, 'name' => null];
            }
        } catch (PlayerNotFound) {
            // Player not found by code, treat as free text
        }

        return ['player' => null, 'name' => $buyerInput];
    }
}
