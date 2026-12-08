<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivisionPuzzle;

readonly final class LeagueDivisionPuzzleRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<LeagueDivisionPuzzle>
     */
    public function ofLeague(League $league): array
    {
        /** @var list<LeagueDivisionPuzzle> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('item')
            ->from(LeagueDivisionPuzzle::class, 'item')
            ->where('item.league = :league')
            ->setParameter('league', $league)
            ->orderBy('item.id')
            ->getQuery()
            ->getResult();

        return $items;
    }

    public function save(LeagueDivisionPuzzle $item): void
    {
        $this->entityManager->persist($item);
    }

    public function delete(LeagueDivisionPuzzle $item): void
    {
        $this->entityManager->remove($item);
    }
}
