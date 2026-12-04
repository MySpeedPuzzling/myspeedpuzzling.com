<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;

readonly final class LeagueWeekRoundRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<LeagueWeekRound> by week position
     */
    public function ofLeague(League $league): array
    {
        /** @var list<LeagueWeekRound> $rounds */
        $rounds = $this->entityManager->createQueryBuilder()
            ->select('weekRound', 'week', 'round')
            ->from(LeagueWeekRound::class, 'weekRound')
            ->join('weekRound.week', 'week')
            ->join('weekRound.round', 'round')
            ->where('week.league = :league')
            ->setParameter('league', $league)
            ->orderBy('week.position')
            ->addOrderBy('round.startsAt')
            ->addOrderBy('weekRound.id')
            ->getQuery()
            ->getResult();

        return $rounds;
    }

    /**
     * @return list<LeagueWeekRound>
     */
    public function ofLeagueDivision(LeagueDivision $division): array
    {
        /** @var list<LeagueWeekRound> $rounds */
        $rounds = $this->entityManager->createQueryBuilder()
            ->select('weekRound')
            ->from(LeagueWeekRound::class, 'weekRound')
            ->where('weekRound.leagueDivision = :division')
            ->setParameter('division', $division)
            ->getQuery()
            ->getResult();

        return $rounds;
    }

    public function save(LeagueWeekRound $weekRound): void
    {
        $this->entityManager->persist($weekRound);
    }

    public function delete(LeagueWeekRound $weekRound): void
    {
        $this->entityManager->remove($weekRound);
    }
}
