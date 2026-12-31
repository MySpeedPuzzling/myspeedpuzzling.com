<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Entity\StopwatchPerson;

readonly final class StopwatchPersonRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $personId): null|StopwatchPerson
    {
        return Uuid::isValid($personId) ? $this->entityManager->find(StopwatchPerson::class, $personId) : null;
    }

    /**
     * @return list<StopwatchPerson>
     */
    public function ofStopwatch(Stopwatch $stopwatch): array
    {
        return $this->entityManager->getRepository(StopwatchPerson::class)->findBy(['stopwatch' => $stopwatch], ['position' => 'ASC']);
    }

    public function save(StopwatchPerson $person): void
    {
        $this->entityManager->persist($person);
    }

    public function delete(StopwatchPerson $person): void
    {
        $this->entityManager->remove($person);
    }
}
