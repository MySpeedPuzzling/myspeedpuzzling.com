<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\OnlineLounge;

readonly final class OnlineLoungeRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function ofScope(string $scope): null|OnlineLounge
    {
        return $this->entityManager->getRepository(OnlineLounge::class)->findOneBy(['scope' => strtolower($scope)]);
    }

    public function save(OnlineLounge $lounge): void
    {
        $this->entityManager->persist($lounge);
    }
}
