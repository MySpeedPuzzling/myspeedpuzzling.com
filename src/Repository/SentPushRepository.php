<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\SentPush;

readonly final class SentPushRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $id): null|SentPush
    {
        return $this->entityManager->find(SentPush::class, $id);
    }

    public function save(SentPush $push): void
    {
        $this->entityManager->persist($push);
    }
}
