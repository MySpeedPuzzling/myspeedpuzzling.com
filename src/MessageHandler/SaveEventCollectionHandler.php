<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EventCollection;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\CompetitionSeriesNotFound;
use SpeedPuzzling\Web\Exceptions\EventCollectionAnswersMissing;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\SaveEventCollection;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Repository\EventCollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SaveEventCollectionHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private CompetitionRepository $competitionRepository,
        private CompetitionSeriesRepository $competitionSeriesRepository,
        private EventCollectionRepository $eventCollectionRepository,
        private EventCollectionAccess $eventCollectionAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws EventCollectionNotFound not the event's team
     * @throws EventCollectionAnswersMissing
     * @throws CompetitionNotFound
     * @throws CompetitionSeriesNotFound
     */
    public function __invoke(SaveEventCollection $message): void
    {
        $this->eventCollectionAccess->assertManages($this->playerRepository->get($message->playerId), $message->home);

        $collection = $this->eventCollectionRepository->findByHome($message->home);
        $now = $this->clock->now();

        if ($message->enabled === false) {
            // Never turned on: nothing to hide
            $collection?->turnOff($now);

            return;
        }

        if ($message->whoCanAdd === null || $message->whoCanSee === null) {
            throw new EventCollectionAnswersMissing();
        }

        if ($collection !== null) {
            $collection->turnOn($message->whoCanAdd, $message->whoCanSee, $now);

            return;
        }

        $this->eventCollectionRepository->save(new EventCollection(
            id: Uuid::uuid7(),
            competition: $message->home->competitionId !== null ? $this->competitionRepository->get($message->home->competitionId) : null,
            series: $message->home->seriesId !== null ? $this->competitionSeriesRepository->get($message->home->seriesId) : null,
            whoCanAdd: $message->whoCanAdd,
            whoCanSee: $message->whoCanSee,
            createdAt: $now,
        ));
    }
}
