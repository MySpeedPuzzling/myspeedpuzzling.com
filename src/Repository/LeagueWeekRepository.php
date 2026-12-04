<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueWeek;

readonly final class LeagueWeekRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<LeagueWeek> by position
     */
    public function ofLeague(League $league): array
    {
        /** @var list<LeagueWeek> $weeks */
        $weeks = $this->entityManager->createQueryBuilder()
            ->select('week')
            ->from(LeagueWeek::class, 'week')
            ->where('week.league = :league')
            ->setParameter('league', $league)
            ->orderBy('week.position')
            ->addOrderBy('week.id')
            ->getQuery()
            ->getResult();

        return $weeks;
    }

    public function save(LeagueWeek $week): void
    {
        $this->entityManager->persist($week);
    }

    /**
     * Its week rounds cascade in the database.
     */
    public function delete(LeagueWeek $week): void
    {
        $this->entityManager->remove($week);
    }
}
