<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionSeries;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;

readonly final class LeagueRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function get(string $leagueId): League
    {
        return $this->find($leagueId) ?? throw new LeagueNotFound();
    }

    public function find(string $leagueId): null|League
    {
        if (!Uuid::isValid($leagueId)) {
            return null;
        }

        return $this->entityManager->find(League::class, $leagueId);
    }

    public function findBySlug(string $slug): null|League
    {
        return $this->entityManager->getRepository(League::class)->findOneBy(['slug' => $slug]);
    }

    public function countOfSeries(CompetitionSeries $series): int
    {
        return $this->count('league.series = :home', $series);
    }

    public function countOfOrganization(Organization $organization): int
    {
        return $this->count('league.organization = :home', $organization);
    }

    public function save(League $league): void
    {
        $this->entityManager->persist($league);
    }

    /**
     * Its divisions, sides, weeks, week rounds, teams and links cascade in the database.
     */
    public function delete(League $league): void
    {
        $this->entityManager->remove($league);
    }

    private function count(string $condition, object $home): int
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(league.id)')
            ->from(League::class, 'league')
            ->where($condition)
            ->setParameter('home', $home)
            ->getQuery()
            ->getSingleScalarResult();

        return is_numeric($count) ? (int) $count : 0;
    }
}
