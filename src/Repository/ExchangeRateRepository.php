<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\ExchangeRate;

readonly final class ExchangeRateRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(DateTimeImmutable $day, string $currency): null|ExchangeRate
    {
        return $this->entityManager->getRepository(ExchangeRate::class)->findOneBy([
            'day' => $day->setTime(0, 0),
            'currency' => $currency,
        ]);
    }

    public function save(ExchangeRate $rate): void
    {
        $this->entityManager->persist($rate);
    }
}
