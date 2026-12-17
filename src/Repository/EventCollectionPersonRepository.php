<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EventCollection;
use SpeedPuzzling\Web\Entity\EventCollectionPerson;
use SpeedPuzzling\Web\Entity\Player;

/**
 * Write side of the chosen people of events' collections (docs/features/collections/event-collections.md)
 */
readonly final class EventCollectionPersonRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $personId): null|EventCollectionPerson
    {
        return Uuid::isValid($personId) ? $this->entityManager->find(EventCollectionPerson::class, $personId) : null;
    }

    public function findOne(EventCollection $collection, Player $player): null|EventCollectionPerson
    {
        return $this->entityManager->getRepository(EventCollectionPerson::class)->findOneBy([
            'collection' => $collection,
            'player' => $player,
        ]);
    }

    public function countOf(EventCollection $collection): int
    {
        return $this->entityManager->getRepository(EventCollectionPerson::class)->count(['collection' => $collection]);
    }

    public function save(EventCollectionPerson $person): void
    {
        $this->entityManager->persist($person);
    }

    public function delete(EventCollectionPerson $person): void
    {
        $this->entityManager->remove($person);
    }
}
