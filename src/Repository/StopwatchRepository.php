<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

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

    public function find(string $stopwatchId): null|Stopwatch
    {
        return Uuid::isValid($stopwatchId) ? $this->entityManager->find(Stopwatch::class, $stopwatchId) : null;
    }
}
