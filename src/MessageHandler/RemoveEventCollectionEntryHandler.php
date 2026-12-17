<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\EventCollectionEntryNotFound;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RemoveEventCollectionEntry;
use SpeedPuzzling\Web\Repository\EventCollectionEntryRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Value\EventCollectionHome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveEventCollectionEntryHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private EventCollectionEntryRepository $eventCollectionEntryRepository,
        private EventCollectionAccess $eventCollectionAccess,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws EventCollectionEntryNotFound also for somebody else's entry - it gives nothing away
     */
    public function __invoke(RemoveEventCollectionEntry $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $entry = $this->eventCollectionEntryRepository->get($message->entryId);

        if ($entry->player->id->equals($player->id) === false) {
            try {
                $this->eventCollectionAccess->assertManages($player, EventCollectionHome::of($entry->collection));
            } catch (EventCollectionNotFound) {
                throw new EventCollectionEntryNotFound();
            }
        }

        $this->eventCollectionEntryRepository->delete($entry);
    }
}
