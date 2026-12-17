<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EventCollection;
use SpeedPuzzling\Web\Entity\EventCollectionEntry;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\EventCollectionEntryNotFound;

/**
 * Write side of the puzzles in events' collections (docs/features/collections/event-collections.md)
 */
readonly final class EventCollectionEntryRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws EventCollectionEntryNotFound
     */
    public function get(string $entryId): EventCollectionEntry
    {
        if (Uuid::isValid($entryId) === false) {
            throw new EventCollectionEntryNotFound();
        }

        return $this->entityManager->find(EventCollectionEntry::class, $entryId) ?? throw new EventCollectionEntryNotFound();
    }

    /**
     * The puzzles the player has in the collection - also one nobody is shown right now (kept secret): the cap counts
     * what is stored
     *
     * @return array<string, true> lower-case puzzle ids
     */
    public function puzzleIdsOf(EventCollection $collection, Player $player): array
    {
        /** @var list<EventCollectionEntry> $entries */
        $entries = $this->entityManager->getRepository(EventCollectionEntry::class)->findBy([
            'collection' => $collection,
            'player' => $player,
        ]);
        $ids = [];

        foreach ($entries as $entry) {
            $ids[strtolower($entry->puzzle->id->toString())] = true;
        }

        return $ids;
    }

    public function save(EventCollectionEntry $entry): void
    {
        $this->entityManager->persist($entry);
    }

    public function delete(EventCollectionEntry $entry): void
    {
        $this->entityManager->remove($entry);
    }
}
