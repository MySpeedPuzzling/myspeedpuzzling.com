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

    /**
     * The same for many days at once - one statement
     *
     * @param list<string> $scopes
     * @return array<string, OnlineLounge> by scope
     */
    public function ofScopes(array $scopes): array
    {
        if ($scopes === []) {
            return [];
        }

        $byScope = [];

        foreach ($this->entityManager->getRepository(OnlineLounge::class)->findBy(['scope' => array_map(strtolower(...), $scopes)]) as $lounge) {
            $byScope[strtolower($lounge->scope)] = $lounge;
        }

        return $byScope;
    }

    public function save(OnlineLounge $lounge): void
    {
        $this->entityManager->persist($lounge);
    }
}
