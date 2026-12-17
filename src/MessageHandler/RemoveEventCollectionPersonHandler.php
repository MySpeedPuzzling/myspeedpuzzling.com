<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\EventCollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RemoveEventCollectionPerson;
use SpeedPuzzling\Web\Repository\EventCollectionPersonRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Value\EventCollectionHome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveEventCollectionPersonHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private EventCollectionPersonRepository $eventCollectionPersonRepository,
        private EventCollectionAccess $eventCollectionAccess,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws EventCollectionNotFound
     */
    public function __invoke(RemoveEventCollectionPerson $message): void
    {
        $person = $this->eventCollectionPersonRepository->find($message->personId) ?? throw new EventCollectionNotFound();
        $this->eventCollectionAccess->assertManages($this->playerRepository->get($message->playerId), EventCollectionHome::of($person->collection));

        $this->eventCollectionPersonRepository->delete($person);
    }
}
