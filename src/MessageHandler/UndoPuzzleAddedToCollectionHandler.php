<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\WishListItem;
use SpeedPuzzling\Web\Exceptions\CollectionItemHoldsMore;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\UndoPuzzleAddedToCollection;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CopyPhotoRepository;
use SpeedPuzzling\Web\Repository\LentPuzzleRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Repository\WishListItemRepository;
use SpeedPuzzling\Web\Services\AwaitedPuzzles;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\BareCollectionItem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class UndoPuzzleAddedToCollectionHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private CollectionItemRepository $collectionItemRepository,
        private CopyPhotoRepository $copyPhotoRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private LentPuzzleRepository $lentPuzzleRepository,
        private WishListItemRepository $wishListItemRepository,
        private AwaitedPuzzles $awaitedPuzzles,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Everything the message names comes from the page: each id is the player's own and of this puzzle, or it is left alone.
     *
     * @throws CollectionItemHoldsMore something was written on it since: it stays, and so does everything the add did
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     */
    public function __invoke(UndoPuzzleAddedToCollection $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $puzzle = $this->puzzleRepository->get($message->puzzleId);
        $this->secretPuzzleAccess->assertPuzzleWritableBy($puzzle, $message->playerId);

        try {
            $item = $this->collectionItemRepository->get($message->collectionItemId);
        } catch (CollectionItemNotFound) {
            return;
        }

        if ($item->player->id->equals($player->id) === false || $item->puzzle->id->equals($puzzle->id) === false) {
            return;
        }

        if (
            BareCollectionItem::is($item, $this->copyPhotoRepository->ofCollectionItems([$item]) !== []) === false
            || $this->sellSwapListItemRepository->findByPlayerAndPuzzle($player, $puzzle) !== null
            || $this->lentPuzzleRepository->findByOwnerAndPuzzle($player, $puzzle) !== null
        ) {
            throw new CollectionItemHoldsMore();
        }

        $this->collectionItemRepository->delete($item);
        $this->awaitedPuzzles->neverGotten($message->awaitedItemIds, $message->playerId, $message->puzzleId);

        if ($message->wishedAt !== null && $this->wishListItemRepository->findByPlayerAndPuzzle($player, $puzzle) === null) {
            $this->wishListItemRepository->save(new WishListItem(
                $this->wishListItemRepository->freeId($message->wishListItemId),
                $player,
                $puzzle,
                // Only such a wish goes when the puzzle comes
                removeOnCollectionAdd: true,
                addedAt: min($message->wishedAt, $this->clock->now()),
            ));
        }
    }
}
