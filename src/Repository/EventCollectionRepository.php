<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EventCollection;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotFound;
use SpeedPuzzling\Web\Value\EventCollectionHome;

/**
 * Write side of events' collections (docs/features/collections/event-collections.md)
 */
readonly final class EventCollectionRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws EventCollectionNotFound
     */
    public function get(string $collectionId): EventCollection
    {
        if (Uuid::isValid($collectionId) === false) {
            throw new EventCollectionNotFound();
        }

        return $this->entityManager->find(EventCollection::class, $collectionId) ?? throw new EventCollectionNotFound();
    }

    /**
     * Turned on or off - null when nobody ever turned it on
     */
    public function findByHome(EventCollectionHome $home): null|EventCollection
    {
        if (Uuid::isValid($home->seriesId ?? (string) $home->competitionId) === false) {
            return null;
        }

        return $this->entityManager->getRepository(EventCollection::class)->findOneBy(
            $home->seriesId !== null ? ['series' => $home->seriesId] : ['competition' => $home->competitionId],
        );
    }

    public function save(EventCollection $collection): void
    {
        $this->entityManager->persist($collection);
    }
}
