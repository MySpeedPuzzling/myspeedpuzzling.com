<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeaguePuzzleSetItem;

readonly final class LeaguePuzzleSetItemRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<LeaguePuzzleSetItem>
     */
    public function ofLeague(League $league): array
    {
        /** @var list<LeaguePuzzleSetItem> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('item')
            ->from(LeaguePuzzleSetItem::class, 'item')
            ->where('item.league = :league')
            ->setParameter('league', $league)
            ->orderBy('item.position')
            ->addOrderBy('item.id')
            ->getQuery()
            ->getResult();

        return $items;
    }

    public function save(LeaguePuzzleSetItem $item): void
    {
        $this->entityManager->persist($item);
    }

    public function delete(LeaguePuzzleSetItem $item): void
    {
        $this->entityManager->remove($item);
    }
}
