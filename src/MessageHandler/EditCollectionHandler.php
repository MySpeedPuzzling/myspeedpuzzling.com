<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\EditCollection;
use SpeedPuzzling\Web\Message\SettleToDoList;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class EditCollectionHandler
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private MessageBusInterface $messageBus,
        private CollectionAccess $collectionAccess,
    ) {
    }

    /**
     * @throws CollectionNotFound
     */
    public function __invoke(EditCollection $message): void
    {
        $collection = $this->collectionRepository->get($message->collectionId);

        // The holder - or of an organization's collection its team (organization-collections.md O5); its librarian edits the
        // name, the description and the look, never who can see it or what it is (O23)
        $manages = $this->collectionAccess->managesNow($collection, $message->playerId);

        if ($manages === false && $this->collectionAccess->isLibrarianNow($collection, $message->playerId) === false) {
            throw new CollectionNotFound();
        }

        $collection->changeName($message->name);
        $collection->changeDescription($message->description);

        if ($manages === false) {
            $collection->changeLook($message->icon, $message->color);

            return;
        }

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
