<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CallMeasurementResult;

readonly final class CallMeasurementResultRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findByRun(string $runId): null|CallMeasurementResult
    {
        return $this->entityManager->getRepository(CallMeasurementResult::class)->findOneBy(['runId' => $runId]);
    }

    public function save(CallMeasurementResult $result): void
    {
        $this->entityManager->persist($result);
    }
}
