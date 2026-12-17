<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EventCollection;
use SpeedPuzzling\Web\Entity\EventCollectionPerson;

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

    /**
     * Everybody chosen, in one statement
     *
     * @return array<string, true> lower-case player ids
     */
    public function playerIdsOf(EventCollection $collection): array
    {
        $ids = [];

        foreach ($this->entityManager->getRepository(EventCollectionPerson::class)->findBy(['collection' => $collection]) as $person) {
            $ids[strtolower($person->player->id->toString())] = true;
        }

        return $ids;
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
