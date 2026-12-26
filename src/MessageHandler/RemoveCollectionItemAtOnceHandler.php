<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Exceptions\CollectionItemHoldsMore;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\RemoveCollectionItemAtOnce;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CopyPhotoRepository;
use SpeedPuzzling\Web\Repository\LentPuzzleRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Value\BareCollectionItem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveCollectionItemAtOnceHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private CollectionItemRepository $collectionItemRepository,
        private CopyPhotoRepository $copyPhotoRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private LentPuzzleRepository $lentPuzzleRepository,
    ) {
    }

    /**
     * The page may be an hour old: what it offered is decided again here, from what is stored now.
     *
     * @throws CollectionItemHoldsMore
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     */
    public function __invoke(RemoveCollectionItemAtOnce $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $puzzle = $this->puzzleRepository->get($message->puzzleId);

        $open = array_values(array_filter(
            $this->collectionItemRepository->findByPlayerAndPuzzle($message->playerId, $message->puzzleId),
            static fn (CollectionItem $item): bool => $item->isOpen(),
        ));

        // Gone already (another tab): what the tap wanted
        if ($open === []) {
            return;
        }

        $item = array_find($open, static fn (CollectionItem $item): bool => $item->id->toString() === $message->collectionItemId);

        if ($item === null) {
            // The line named one list, and it is off it already. The switch meant the only one there was: it is another now
            if ($message->fromItsLine) {
                return;
            }

            throw new CollectionItemHoldsMore();
        }

        $isBare = BareCollectionItem::is($item, $this->copyPhotoRepository->ofCollectionItems([$item]) !== []);
        $isForSale = $this->sellSwapListItemRepository->findByPlayerAndPuzzle($player, $puzzle) !== null;
        $isLent = $this->lentPuzzleRepository->findByOwnerAndPuzzle($player, $puzzle) !== null;
        $goes = $message->fromItsLine
            ? BareCollectionItem::leavesItsLineAtOnce($item->countsAsOwned(), $item->collection?->organization !== null, $isBare, $isForSale, $isLent)
            : BareCollectionItem::goesAtOnce(count($open), $item->countsAsOwned(), $isBare, $isForSale, $isLent);

        if ($goes === false) {
            throw new CollectionItemHoldsMore();
        }

        $this->collectionItemRepository->delete($item);
    }
}
