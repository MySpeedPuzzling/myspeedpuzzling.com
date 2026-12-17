<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Exceptions\NotPossibleOnThisList;
use SpeedPuzzling\Web\Message\OpenCollectionItemAgain;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class OpenCollectionItemAgainHandler
{
    public function __construct(
        private CollectionItemRepository $collectionItemRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CollectionItemNotFound somebody else's item is not there at all
     * @throws NotPossibleOnThisList
     */
    public function __invoke(OpenCollectionItemAgain $message): void
    {
        $item = $this->collectionItemRepository->get($message->collectionItemId);

        if ($item->player->id->toString() !== $message->playerId) {
            throw new CollectionItemNotFound();
        }

        if ($item->collection?->type->keepsDone() !== true) {
            throw new NotPossibleOnThisList();
        }

        if ($item->doneAt !== null) {
            $item->openAgain($this->clock->now());
        }
    }
}
