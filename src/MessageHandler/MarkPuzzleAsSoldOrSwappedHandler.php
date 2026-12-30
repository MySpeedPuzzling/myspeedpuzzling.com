<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SoldSwappedItem;
use SpeedPuzzling\Web\Entity\SoldSwappedItemBoxPuzzle;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Message\MarkPuzzleAsSoldOrSwapped;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemBoxPuzzleRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Repository\SoldSwappedItemBoxPuzzleRepository;
use SpeedPuzzling\Web\Repository\SoldSwappedItemRepository;
use SpeedPuzzling\Web\Results\PreviouslyOwned\SaleAtHome;
use SpeedPuzzling\Web\Services\ListingPhotos\ListingPhotosGoing;
use SpeedPuzzling\Web\Services\PreviouslyOwned\SoldCopyLeavesHome;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\SellSwap\SellerOffersLock;
use SpeedPuzzling\Web\Value\SoldOffer;
use SpeedPuzzling\Web\Services\SystemMessageSender;
use SpeedPuzzling\Web\Value\HowPuzzleLeft;
use SpeedPuzzling\Web\Value\SystemMessageType;
use SpeedPuzzling\Web\Services\ListingRequest\ListingRequestCloser;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class MarkPuzzleAsSoldOrSwappedHandler
{
    public function __construct(
        private SellerOffersLock $sellerOffersLock,
        private ListingRequestCloser $listingRequestCloser,
        private ListingPhotosGoing $listingPhotosGoing,
        private ConversationRepository $conversationRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private SellSwapListItemBoxPuzzleRepository $listingBoxPuzzleRepository,
        private SoldSwappedItemRepository $soldSwappedItemRepository,
        private SoldSwappedItemBoxPuzzleRepository $saleBoxPuzzleRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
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
        $this->sellerOffersLock->lock([$message->playerId]);

        $item = $this->sellSwapListItemRepository->getAsStoredNow($message->sellSwapListItemId);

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
        $sales = $this->recordSales([$item], $buyerPlayer, $buyerName);

        $soldList = $message->soldListId === null ? null : $this->soldListOf($item->player, $message->soldListId);

        $atHome = $this->removeEverywhere(
            [$item],
            $sales,
            $message->howForBoth,
            $message->keepInCollection,
        )[0];

        if ($soldList !== null) {
            foreach ($this->puzzlesForSoldList($sales[0]) as $puzzleId) {
                ($this->addPuzzleToCollection)(new AddPuzzleToCollection(
                    playerId: $message->playerId,
                    puzzleId: $puzzleId,
                    collectionId: $soldList->id->toString(),
                    comment: null,
                ));
            }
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
     * Every puzzle of the box. One that became a competition's secret after the box was offered takes nothing personal
     * before its reveal: it is left out, the sale is what matters.
     *
     * @return list<string>
     */
    private function puzzlesForSoldList(SoldOffer $sold): array
    {
        $puzzleIds = array_map(static fn (Puzzle $puzzle): string => $puzzle->id->toString(), $sold->puzzles);

        if (count($puzzleIds) === 1) {
            return $puzzleIds;
        }

        $secret = $this->secretPuzzleAccess->pendingRevealAmong($puzzleIds);

        return array_values(array_filter($puzzleIds, static fn (string $puzzleId): bool => isset($secret[$puzzleId]) === false));
    }

    /**
     * The sold/swapped history rows and the conversations' system message. Kept apart from removeEverywhere(): the message
     * sender flushes, and a flush must not meet a conversation whose listing was already deleted.
     *
     * @param list<SellSwapListItem> $items listings of one seller
     * @return list<SoldOffer> in the order of the listings, one sale for a whole box
     */
    public function recordSales(array $items, null|Player $buyerPlayer, null|string $buyerName): array
    {
        $sales = [];
        $places = $this->listingBoxPuzzleRepository->ofOffers($items);

        foreach ($items as $item) {
            // Create history record (TransactionCompleted domain event is dispatched from entity after flush). The listing is
            // deleted below: its price (at this moment) with the list's currency, when it was listed and its condition live on in the sale (AI-92)
            $sale = new SoldSwappedItem(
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
                boxName: $item->boxName,
                boxPuzzlesCount: $item->boxPuzzlesCount,
            );

            $this->soldSwappedItemRepository->save($sale);
            $puzzles = [$item->puzzle];

            foreach ($places[$item->id->toString()] ?? [] as $place) {
                $this->saleBoxPuzzleRepository->save(new SoldSwappedItemBoxPuzzle(Uuid::uuid7(), $sale, $place->puzzle, $place->position));
                $puzzles[] = $place->puzzle;
            }

            $sales[] = new SoldOffer($sale, $puzzles);
        }

        // Send system messages BEFORE deleting the items (deletion nullifies FK on conversations)
        $this->systemMessageSender->sendAboutListings($items, SystemMessageType::ListingSold, $buyerPlayer?->id);

        return $sales;
    }

    /**
     * The listings leave the sell/swap list with their public photos; what happens at home - one copy less, the puzzle
     * gone into "Previously owned", or nothing - is SoldCopyLeavesHome's (call it after recordSales(), whose sender
     * flushes).
     *
     * @param list<SellSwapListItem> $items
     * @param list<SoldOffer> $sales what recordSales() made of them
     * @return list<SaleAtHome> in the order of the sales
     */
    public function removeEverywhere(
        array $items,
        array $sales,
        null|HowPuzzleLeft $howForBoth,
        bool $keepInCollection = false,
    ): array {
        // The chats about them stay; their link goes before a later flush of this request meets the deleted listing
        foreach ($this->conversationRepository->findAllByListItems($items) as $conversation) {
            $conversation->listingLeft();
        }

        $this->listingPhotosGoing->listingsGoing($items);

        foreach ($items as $item) {
            $this->sellSwapListItemRepository->delete($item);
        }

        return $this->soldCopyLeavesHome->afterSales($sales, $howForBoth, $keepInCollection);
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
