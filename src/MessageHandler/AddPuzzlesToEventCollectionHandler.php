<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EventCollectionEntry;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Exceptions\EventCollectionEntriesLimitReached;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotFound;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotOpen;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\AddPuzzlesToEventCollection;
use SpeedPuzzling\Web\Repository\EventCollectionEntryRepository;
use SpeedPuzzling\Web\Repository\EventCollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AddPuzzlesToEventCollectionHandler
{
    public function __construct(
        private EventCollectionAccess $eventCollectionAccess,
        private EventCollectionRepository $eventCollectionRepository,
        private EventCollectionEntryRepository $eventCollectionEntryRepository,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * A puzzle that is still secret is left out exactly like one that does not exist - whoever asks, its organisers too:
     * the answer says only how many could not be added. Nothing is added when the rest would not fit under the cap.
     *
     * @throws PlayerNotFound
     * @throws EventCollectionNotFound
     * @throws EventCollectionNotOpen
     * @throws EventCollectionEntriesLimitReached
     */
    public function __invoke(AddPuzzlesToEventCollection $message): SelectedPuzzlesOutcome
    {
        $this->eventCollectionAccess->getForAdding($message->collectionId, $message->playerId);

        $collection = $this->eventCollectionRepository->get($message->collectionId);
        $player = $this->playerRepository->get($message->playerId);
        $now = $this->clock->now();

        $asked = array_values(array_unique(array_map(strtolower(...), $message->puzzleIds)));
        $mine = $this->eventCollectionEntryRepository->puzzleIdsOf($collection, $player);

        $usable = array_filter(
            $this->puzzleRepository->findByIds(array_values(array_filter($asked, Uuid::isValid(...)))),
            static fn (Puzzle $puzzle): bool => $puzzle->isHiddenAt($now) === false,
        );
        $new = array_filter($usable, static fn (Puzzle $puzzle): bool => isset($mine[strtolower($puzzle->id->toString())]) === false);

        if (count($mine) + count($new) > EventCollectionEntry::MAX_PER_PERSON) {
            throw new EventCollectionEntriesLimitReached();
        }

        foreach ($new as $puzzle) {
            $this->eventCollectionEntryRepository->save(new EventCollectionEntry(
                id: Uuid::uuid7(),
                collection: $collection,
                puzzle: $puzzle,
                player: $player,
                addedAt: $now,
            ));
        }

        return new SelectedPuzzlesOutcome(
            changed: count($new),
            alreadyThere: count($usable) - count($new),
            skipped: count($asked) - count($usable),
        );
    }
}
