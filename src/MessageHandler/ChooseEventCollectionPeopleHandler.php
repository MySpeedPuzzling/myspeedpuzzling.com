<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EventCollectionPerson;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotFound;
use SpeedPuzzling\Web\Exceptions\EventCollectionPeopleLimitReached;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ChooseEventCollectionPeople;
use SpeedPuzzling\Web\Repository\EventCollectionPersonRepository;
use SpeedPuzzling\Web\Repository\EventCollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Value\EventCollectionHome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChooseEventCollectionPeopleHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private EventCollectionRepository $eventCollectionRepository,
        private EventCollectionPersonRepository $eventCollectionPersonRepository,
        private EventCollectionAccess $eventCollectionAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Somebody chosen already is skipped.
     *
     * @throws PlayerNotFound
     * @throws EventCollectionNotFound
     * @throws EventCollectionPeopleLimitReached
     */
    public function __invoke(ChooseEventCollectionPeople $message): void
    {
        $collection = $this->eventCollectionRepository->get($message->collectionId);
        $this->eventCollectionAccess->assertManages($this->playerRepository->get($message->playerId), EventCollectionHome::of($collection));

        $room = EventCollectionPerson::MAX_PER_COLLECTION - $this->eventCollectionPersonRepository->countOf($collection);

        foreach (array_unique(array_map(strtolower(...), $message->chosenPlayerIds)) as $chosenPlayerId) {
            $chosen = $this->playerRepository->get($chosenPlayerId);

            if ($this->eventCollectionPersonRepository->findOne($collection, $chosen) !== null) {
                continue;
            }

            if ($room <= 0) {
                throw new EventCollectionPeopleLimitReached();
            }

            $this->eventCollectionPersonRepository->save(new EventCollectionPerson(Uuid::uuid7(), $collection, $chosen, $this->clock->now()));
            $room--;
        }
    }
}
