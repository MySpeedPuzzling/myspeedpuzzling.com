<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueEntrantLink;

readonly final class LeagueEntrantLinkRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<LeagueEntrantLink> the participant's links in the league (linked and refused)
     */
    public function ofParticipant(League $league, CompetitionParticipant $participant): array
    {
        /** @var list<LeagueEntrantLink> $links */
        $links = $this->entityManager->createQueryBuilder()
            ->select('link')
            ->from(LeagueEntrantLink::class, 'link')
            ->where('link.league = :league')
            ->andWhere('link.participant = :participant')
            ->setParameter('league', $league)
            ->setParameter('participant', $participant)
            ->getQuery()
            ->getResult();

        return $links;
    }

    /**
     * @return list<LeagueEntrantLink> the team's links (linked and refused)
     */
    public function ofEntrant(LeagueEntrant $entrant): array
    {
        /** @var list<LeagueEntrantLink> $links */
        $links = $this->entityManager->createQueryBuilder()
            ->select('link')
            ->from(LeagueEntrantLink::class, 'link')
            ->where('link.entrant = :entrant')
            ->setParameter('entrant', $entrant)
            ->getQuery()
            ->getResult();

        return $links;
    }

    /**
     * @return list<LeagueEntrantLink>
     */
    public function ofLeague(League $league): array
    {
        /** @var list<LeagueEntrantLink> $links */
        $links = $this->entityManager->createQueryBuilder()
            ->select('link')
            ->from(LeagueEntrantLink::class, 'link')
            ->where('link.league = :league')
            ->setParameter('league', $league)
            ->orderBy('link.createdAt')
            ->addOrderBy('link.id')
            ->getQuery()
            ->getResult();

        return $links;
    }

    public function save(LeagueEntrantLink $link): void
    {
        $this->entityManager->persist($link);
    }

    public function delete(LeagueEntrantLink $link): void
    {
        $this->entityManager->remove($link);
    }
}
