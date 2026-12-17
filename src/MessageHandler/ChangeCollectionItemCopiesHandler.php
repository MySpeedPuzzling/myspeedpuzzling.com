<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidCopies;
use SpeedPuzzling\Web\Exceptions\NotPossibleOnThisList;
use SpeedPuzzling\Web\Message\ChangeCollectionItemCopies;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChangeCollectionItemCopiesHandler
{
    public function __construct(
        private CollectionItemRepository $collectionItemRepository,
    ) {
    }

    /**
     * @throws CollectionItemNotFound somebody else's item is not there at all
     * @throws NotPossibleOnThisList the item is on a list of puzzles the player does not (necessarily) have
     * @throws InvalidCopies outside 1 to CollectionItem::MAX_COPIES - nothing is changed
     */
    public function __invoke(ChangeCollectionItemCopies $message): void
    {
        $item = $this->collectionItemRepository->get($message->collectionItemId);

        if ($item->player->id->toString() !== $message->playerId) {
            throw new CollectionItemNotFound();
        }

        if ($item->countsAsOwned() === false) {
            throw new NotPossibleOnThisList();
        }

        $item->changeCopies($message->copies);
        $this->collectionItemRepository->save($item);
    }
}
