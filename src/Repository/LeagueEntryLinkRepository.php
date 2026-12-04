<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueEntryLink;
use SpeedPuzzling\Web\Value\RoundEntryRef;

readonly final class LeagueEntryLinkRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findOfEntry(League $league, RoundEntryRef $entry): null|LeagueEntryLink
    {
        /** @var null|LeagueEntryLink $link */
        $link = $this->entityManager->createQueryBuilder()
            ->select('link')
            ->from(LeagueEntryLink::class, 'link')
            ->where('link.league = :league')
            ->andWhere($entry->isTeam() ? 'link.team = :entry' : 'link.participantRound = :entry')
            ->setParameter('league', $league)
            ->setParameter('entry', $entry->id)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $link;
    }

    /**
     * Every league's overrides of these teams (pair/team entries) - ParticipantImportApplier keeps them across a regroup.
     *
     * @param list<string> $teamIds
     *
     * @return list<LeagueEntryLink>
     */
    public function ofTeams(array $teamIds): array
    {
        if ($teamIds === []) {
            return [];
        }

        /** @var list<LeagueEntryLink> $links */
        $links = $this->entityManager->createQueryBuilder()
            ->select('link')
            ->from(LeagueEntryLink::class, 'link')
            ->where('link.team IN (:teams)')
            ->setParameter('teams', $teamIds)
            ->orderBy('link.id')
            ->getQuery()
            ->getResult();

        return $links;
    }

    /**
     * @return list<LeagueEntryLink>
     */
    public function ofEntrant(LeagueEntrant $entrant): array
    {
        /** @var list<LeagueEntryLink> $links */
        $links = $this->entityManager->createQueryBuilder()
            ->select('link')
            ->from(LeagueEntryLink::class, 'link')
            ->where('link.entrant = :entrant')
            ->setParameter('entrant', $entrant)
            ->getQuery()
            ->getResult();

        return $links;
    }

    /**
     * @return list<LeagueEntryLink>
     */
    public function ofLeague(League $league): array
    {
        /** @var list<LeagueEntryLink> $links */
        $links = $this->entityManager->createQueryBuilder()
            ->select('link')
            ->from(LeagueEntryLink::class, 'link')
            ->where('link.league = :league')
            ->setParameter('league', $league)
            ->orderBy('link.createdAt')
            ->addOrderBy('link.id')
            ->getQuery()
            ->getResult();

        return $links;
    }

    public function save(LeagueEntryLink $link): void
    {
        $this->entityManager->persist($link);
    }

    public function delete(LeagueEntryLink $link): void
    {
        $this->entityManager->remove($link);
    }
}
