<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Exceptions\MarketplaceBanned;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsOfferedInBox;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\AddPuzzleToSellSwapList;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\ListingEventLinks;
use SpeedPuzzling\Web\Services\SellSwap\SellerOffersLock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AddPuzzleToSellSwapListHandler
{
    public function __construct(
        private SellerOffersLock $sellerOffersLock,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private ListingEventLinks $listingEventLinks,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     * @throws MarketplaceBanned
     * @throws PuzzleIsOfferedInBox
     */
    public function __invoke(AddPuzzleToSellSwapList $message): void
    {
        $this->sellerOffersLock->lock([$message->playerId]);
        // A merge of the puzzle is over before we look for its offers, and none begins until this one is saved
        $this->sellerOffersLock->holdPuzzles([$message->puzzleId]);

        $player = $this->playerRepository->get($message->playerId);

        if ($player->marketplaceBanned) {
            throw new MarketplaceBanned();
        }

        $puzzle = $this->puzzleRepository->get($message->puzzleId);

        // A secret competition puzzle takes nothing personal before its reveal - from anybody (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertPuzzleWritableBy($puzzle, $message->playerId);

        $existingItem = $this->sellSwapListItemRepository->findByPlayerAndPuzzle($player, $puzzle);

        // Never over the box's price, note and event marks
        if ($existingItem?->isOfWholeBox() === true) {
            throw PuzzleIsOfferedInBox::by($puzzle, $existingItem);
        }

        if ($existingItem !== null) {
            $existingItem->changeListingType($message->listingType);
            $existingItem->changePrice($message->price);
            $existingItem->changeCondition($message->condition);
            $existingItem->changeComment($message->comment);
            $existingItem->changePublishedOnMarketplace($message->publishedOnMarketplace);

            if ($message->eventIds !== null) {
                $this->listingEventLinks->syncWithListingForm($existingItem, $message->eventIds);
            }

            return;
        }

        $sellSwapListItem = new SellSwapListItem(
            Uuid::uuid7(),
            $player,
            $puzzle,
            $message->listingType,
            $message->price,
            $message->condition,
            $message->comment,
            $this->clock->now(),
            $message->publishedOnMarketplace,
        );

        $this->sellSwapListItemRepository->save($sellSwapListItem);

        if ($message->eventIds !== null) {
            $this->listingEventLinks->syncWithListingForm($sellSwapListItem, $message->eventIds);
        }
    }
}
