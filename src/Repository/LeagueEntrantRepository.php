<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;

readonly final class LeagueEntrantRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws LeagueEntrantNotFound also for a team of another league
     */
    public function getOfLeague(League $league, string $entrantId): LeagueEntrant
    {
        if (!Uuid::isValid($entrantId)) {
            throw new LeagueEntrantNotFound();
        }

        $entrant = $this->entityManager->find(LeagueEntrant::class, $entrantId);

        if ($entrant === null || $entrant->league->id->equals($league->id) === false) {
            throw new LeagueEntrantNotFound();
        }

        return $entrant;
    }

    /**
     * @return list<LeagueEntrant> by name, removed teams included (LeagueEntrant::isRemoved())
     */
    public function ofLeague(League $league): array
    {
        /** @var list<LeagueEntrant> $entrants */
        $entrants = $this->entityManager->createQueryBuilder()
            ->select('entrant')
            ->from(LeagueEntrant::class, 'entrant')
            ->where('entrant.league = :league')
            ->setParameter('league', $league)
            ->orderBy('entrant.name')
            ->addOrderBy('entrant.id')
            ->getQuery()
            ->getResult();

        return $entrants;
    }

    /**
     * @return list<LeagueEntrant>
     */
    public function ofDivision(LeagueDivision $division): array
    {
        /** @var list<LeagueEntrant> $entrants */
        $entrants = $this->entityManager->createQueryBuilder()
            ->select('entrant')
            ->from(LeagueEntrant::class, 'entrant')
            ->where('entrant.division = :division')
            ->setParameter('division', $division)
            ->getQuery()
            ->getResult();

        return $entrants;
    }

    /**
     * Removed teams included - they still hold their tickets (League::MAX_ENTRANTS counts them).
     */
    public function countOfLeague(League $league): int
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(entrant.id)')
            ->from(LeagueEntrant::class, 'entrant')
            ->where('entrant.league = :league')
            ->setParameter('league', $league)
            ->getQuery()
            ->getSingleScalarResult();

        return is_numeric($count) ? (int) $count : 0;
    }

    public function save(LeagueEntrant $entrant): void
    {
        $this->entityManager->persist($entrant);
    }

    /**
     * Its links, entry overrides and tickets cascade in the database; the results stay on the events (the next read
     * shows them as "Not in the league yet").
     */
    public function delete(LeagueEntrant $entrant): void
    {
        $this->entityManager->remove($entrant);
    }
}
