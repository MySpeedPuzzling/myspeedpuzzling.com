<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;

readonly final class LeagueDivisionRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<LeagueDivision> by position
     */
    public function ofLeague(League $league): array
    {
        /** @var list<LeagueDivision> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('item')
            ->from(LeagueDivision::class, 'item')
            ->where('item.league = :league')
            ->setParameter('league', $league)
            ->orderBy('item.position')
            ->addOrderBy('item.id')
            ->getQuery()
            ->getResult();

        return $items;
    }

    /**
     * The league's own one, or null (an unknown id, or one of another league).
     */
    public function findOfLeague(League $league, string $id): null|LeagueDivision
    {
        foreach ($this->ofLeague($league) as $item) {
            if ($item->id->toString() === strtolower($id)) {
                return $item;
            }
        }

        return null;
    }

    public function save(LeagueDivision $item): void
    {
        $this->entityManager->persist($item);
    }

    public function delete(LeagueDivision $item): void
    {
        $this->entityManager->remove($item);
    }
}
