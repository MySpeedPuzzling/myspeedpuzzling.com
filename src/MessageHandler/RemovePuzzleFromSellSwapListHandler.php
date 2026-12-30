<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\RemovePuzzleFromSellSwapList;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\SellSwap\OffersLeaveList;
use SpeedPuzzling\Web\Services\SellSwap\SellerOffersLock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemovePuzzleFromSellSwapListHandler
{
    public function __construct(
        private SellerOffersLock $sellerOffersLock,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private OffersLeaveList $offersLeaveList,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     */
    public function __invoke(RemovePuzzleFromSellSwapList $message): void
    {
        $this->sellerOffersLock->lock([$message->playerId]);

        $player = $this->playerRepository->get($message->playerId);
        $puzzle = $this->puzzleRepository->get($message->puzzleId);

        $item = $this->sellSwapListItemRepository->findByPlayerAndPuzzle($player, $puzzle);

        if ($item !== null && ($message->listingId === null || $item->id->toString() === strtolower($message->listingId))) {
            $this->offersLeaveList->remove([$item]);
        }
    }
}
