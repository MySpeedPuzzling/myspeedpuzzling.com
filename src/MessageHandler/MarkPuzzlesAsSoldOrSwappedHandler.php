<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\MarkPuzzlesAsSoldOrSwapped;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Value\HowPuzzleLeft;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use SpeedPuzzling\Web\Services\ListingRequest\ListingRequestCloser;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Marks every selected listing sold/swapped through the single handler's steps, so each one is recorded, its
 * conversations are told and each puzzle leaves home exactly as when marked one by one with the dialog's defaults (one
 * copy less, or the last copy into "Previously owned" - SoldCopyLeavesHome).
 */
#[AsMessageHandler]
readonly final class MarkPuzzlesAsSoldOrSwappedHandler
{
    public function __construct(
        private ListingRequestCloser $listingRequestCloser,
        private PlayerRepository $playerRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private MarkPuzzleAsSoldOrSwappedHandler $markPuzzleAsSoldOrSwapped,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(MarkPuzzlesAsSoldOrSwapped $message): SelectedPuzzlesOutcome
    {
        $player = $this->playerRepository->get($message->playerId);
        $puzzleIds = array_values(array_unique($message->puzzleIds));
        $items = $this->sellSwapListItemRepository->findByPlayerAndPuzzles($player, $puzzleIds);

        // Asks for these listings close first - nobody was named, so a listing reserved for a buyer went to them
        $this->listingRequestCloser->listingsGoing($items, isSale: true);

        // Every sale is recorded (and its conversations told) before any listing is deleted - see recordSale()
        $sales = [];
        foreach ($items as $index => $item) {
            $sales[$index] = $this->markPuzzleAsSoldOrSwapped->recordSale($item, null, null);
        }

        // Per puzzle with the sold dialog's defaults: one copy less, or the last copy into "Previously owned"
        foreach ($items as $index => $item) {
            $this->markPuzzleAsSoldOrSwapped->removeEverywhere($item, $sales[$index], HowPuzzleLeft::fromListing($item->listingType, $message->howForBoth));
        }

        return new SelectedPuzzlesOutcome(
            changed: count($items),
            skipped: count($puzzleIds) - count($items),
        );
    }
}
