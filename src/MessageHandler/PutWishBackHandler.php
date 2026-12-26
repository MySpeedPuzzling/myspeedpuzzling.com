<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\WishListItem;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\PutWishBack;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\WishListItemRepository;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class PutWishBackHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private WishListItemRepository $wishListItemRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     */
    public function __invoke(PutWishBack $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $puzzle = $this->puzzleRepository->get($message->puzzleId);
        $this->secretPuzzleAccess->assertPuzzleWritableBy($puzzle, $message->playerId);

        // Undo tapped twice, or wished for again somewhere else
        if ($this->wishListItemRepository->findByPlayerAndPuzzle($player, $puzzle) !== null) {
            return;
        }

        $this->wishListItemRepository->save(new WishListItem(
            $this->wishListItemRepository->freeId($message->wishListItemId),
            $player,
            $puzzle,
            $message->removeOnCollectionAdd,
            min($message->wishedAt, $this->clock->now()),
        ));
    }
}
