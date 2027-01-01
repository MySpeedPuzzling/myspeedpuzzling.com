<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;

readonly final class StopwatchRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws StopwatchNotFound
     */
    public function get(string $stopwatchId): Stopwatch
    {
        return $this->find($stopwatchId) ?? throw new StopwatchNotFound();
    }

    /**
     * Who changes the list of its people takes the row first: two at once would each count one place too few
     *
     * @throws StopwatchNotFound
     */
    public function getForPeople(string $stopwatchId): Stopwatch
    {
        $stopwatch = Uuid::isValid($stopwatchId) ? $this->entityManager->find(Stopwatch::class, $stopwatchId, LockMode::PESSIMISTIC_WRITE) : null;

        return $stopwatch ?? throw new StopwatchNotFound();
    }

    public function save(Stopwatch $stopwatch): void
    {
        $this->entityManager->persist($stopwatch);
    }

    public function find(string $stopwatchId): null|Stopwatch
    {
        return Uuid::isValid($stopwatchId) ? $this->entityManager->find(Stopwatch::class, $stopwatchId) : null;
    }
}
