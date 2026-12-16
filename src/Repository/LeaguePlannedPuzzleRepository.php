<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeaguePlannedPuzzle;

readonly final class LeaguePlannedPuzzleRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return array<string, LeaguePlannedPuzzle> "team id|round id" => row
     */
    public function ofLeague(League $league): array
    {
        /** @var list<LeaguePlannedPuzzle> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('item')
            ->from(LeaguePlannedPuzzle::class, 'item')
            ->where('item.league = :league')
            ->setParameter('league', $league)
            ->orderBy('item.id')
            ->getQuery()
            ->getResult();
        $byPlace = [];

        foreach ($items as $item) {
            $byPlace[$item->entrant->id->toString() . '|' . $item->round->id->toString()] = $item;
        }

        return $byPlace;
    }

    /**
     * @return list<LeaguePlannedPuzzle>
     */
    public function ofEntrant(LeagueEntrant $entrant): array
    {
        /** @var list<LeaguePlannedPuzzle> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('item')
            ->from(LeaguePlannedPuzzle::class, 'item')
            ->where('item.entrant = :entrant')
            ->setParameter('entrant', $entrant)
            ->orderBy('item.id')
            ->getQuery()
            ->getResult();

        return $items;
    }

    public function save(LeaguePlannedPuzzle $item): void
    {
        $this->entityManager->persist($item);
    }

    public function delete(LeaguePlannedPuzzle $item): void
    {
        $this->entityManager->remove($item);
    }
}
