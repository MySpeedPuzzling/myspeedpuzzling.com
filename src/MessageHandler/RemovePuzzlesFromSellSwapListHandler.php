<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RemovePuzzlesFromSellSwapList;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\SellSwap\OffersLeaveList;
use SpeedPuzzling\Web\Services\SellSwap\SellerOffersLock;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Takes every selected listing off the sell/swap list; its conversations are told, like a single removal.
 */
#[AsMessageHandler]
readonly final class RemovePuzzlesFromSellSwapListHandler
{
    public function __construct(
        private SellerOffersLock $sellerOffersLock,
        private PlayerRepository $playerRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private OffersLeaveList $offersLeaveList,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(RemovePuzzlesFromSellSwapList $message): SelectedPuzzlesOutcome
    {
        $this->sellerOffersLock->lock([$message->playerId]);

        $player = $this->playerRepository->get($message->playerId);
        $puzzleIds = array_values(array_unique($message->puzzleIds));
        $selected = $this->sellSwapListItemRepository->findByPlayerAndPuzzles($player, $puzzleIds);
        // Two ticked puzzles of one box are one offer
        $items = $selected->chosen();

        $this->offersLeaveList->remove($items);

        return new SelectedPuzzlesOutcome(
            changed: count($items),
            skipped: count($puzzleIds) - $selected->countPuzzles(),
        );
    }
}
