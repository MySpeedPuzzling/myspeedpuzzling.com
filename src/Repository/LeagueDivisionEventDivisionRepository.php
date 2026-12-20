<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivisionEventDivision;

readonly final class LeagueDivisionEventDivisionRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<LeagueDivisionEventDivision>
     */
    public function ofLeague(League $league): array
    {
        /** @var list<LeagueDivisionEventDivision> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('item')
            ->from(LeagueDivisionEventDivision::class, 'item')
            ->where('item.league = :league')
            ->setParameter('league', $league)
            ->orderBy('item.id')
            ->getQuery()
            ->getResult();

        return $items;
    }

    public function save(LeagueDivisionEventDivision $item): void
    {
        $this->entityManager->persist($item);
    }

    public function delete(LeagueDivisionEventDivision $item): void
    {
        $this->entityManager->remove($item);
    }
}
