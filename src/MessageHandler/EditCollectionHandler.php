<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\EditCollection;
use SpeedPuzzling\Web\Message\SettleToDoList;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class EditCollectionHandler
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws CollectionNotFound
     */
    public function __invoke(EditCollection $message): void
    {
        $collection = $this->collectionRepository->get($message->collectionId);

        if ($collection->player->id->toString() !== $message->playerId) {
            throw new CollectionNotFound();
        }

        $collection->changeName($message->name);
        $collection->changeDescription($message->description);
        $collection->changeVisibility($message->visibility);
        if ($collection->type !== $message->type) {
            $wasToDo = $collection->type->finishesWhenSolved();
            $collection->changeType($message->type);

            // Switched to To do: the results the player already has finish what they finish - worked out later
            if ($wasToDo === false && $message->type->finishesWhenSolved()) {
                $this->messageBus->dispatch(new SettleToDoList($collection->id->toString()), [new DispatchAfterCurrentBusStamp()]);
            }
        }

        $collection->changeLook($message->icon, $message->color);

        $this->collectionRepository->save($collection);
    }
}
