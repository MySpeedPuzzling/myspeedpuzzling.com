<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionSeries;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Value\OnlineToken;

readonly final class CompetitionRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     */
    public function get(string $competitionId): Competition
    {
        if (!Uuid::isValid($competitionId)) {
            throw new CompetitionNotFound();
        }

        $competition = $this->entityManager->find(Competition::class, $competitionId);

        return $competition ?? throw new CompetitionNotFound();
    }

    /**
     * Read the row again - under the event's lock, after the same request loaded it before taking the lock (its own
     * venue door may have changed meanwhile)
     */
    public function refresh(Competition $competition): void
    {
        $this->entityManager->refresh($competition);
    }

    /**
     * The event behind a join link (docs/features/online-competitions/join-link.md §3.4) - a draft too: the token is the
     * right, like a personal link. Null for an unknown, switched-off or replaced link.
     */
    public function findByOnlineJoinToken(string $token): null|Competition
    {
        if (OnlineToken::looksValid($token) === false) {
            return null;
        }

        return $this->entityManager->getRepository(Competition::class)->findOneBy(['onlineJoinToken' => $token]);
    }

    public function save(Competition $competition): void
    {
        $this->entityManager->persist($competition);
    }

    /**
     * @throws CompetitionNotFound
     */
    public function getBySeriesAndEditionSlug(string $seriesSlug, string $editionSlug): Competition
    {
        /** @var null|Competition $competition */
        $competition = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Competition::class, 'c')
            ->join('c.series', 's')
            ->where('s.slug = :seriesSlug')
            ->andWhere('c.slug = :editionSlug')
            ->setParameter('seriesSlug', $seriesSlug)
            ->setParameter('editionSlug', $editionSlug)
            ->getQuery()
            ->getOneOrNullResult();

        return $competition ?? throw new CompetitionNotFound();
    }

    /**
     * A one-time event's page by its slug (docs/features/galleries.md §6.1 event_photos). An edition's slug is unique only
     * within its series - a standalone event holding the slug wins (EventDetailController's lookup)
     *
     * @throws CompetitionNotFound
     */
    public function getBySlug(string $slug): Competition
    {
        $competition = $this->entityManager->getRepository(Competition::class)->findOneBy(['slug' => $slug], ['series' => 'DESC']);

        return $competition ?? throw new CompetitionNotFound();
    }

    public function delete(Competition $competition): void
    {
        $this->entityManager->remove($competition);
    }

    /**
     * Whether a competition with this id exists - an edition or a one-time event
     */
    public function has(UuidInterface $competitionId): bool
    {
        return $this->entityManager->find(Competition::class, $competitionId) !== null;
    }

    /**
     * The series' editions, by date (undated last)
     *
     * @return list<Competition>
     */
    public function editionsOfSeries(CompetitionSeries $series): array
    {
        /** @var list<Competition> $editions */
        $editions = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Competition::class, 'c')
            ->where('c.series = :series')
            ->setParameter('series', $series)
            // PostgreSQL sorts NULL last in an ascending order
            ->addOrderBy('c.dateFrom')
            ->addOrderBy('c.id')
            ->getQuery()
            ->getResult();

        return $editions;
    }

    /**
     * The organization's one-time events (editions are under it through their series)
     *
     * @return list<Competition>
     */
    public function listOneTimeByOrganization(Organization $organization): array
    {
        /** @var list<Competition> $competitions */
        $competitions = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Competition::class, 'c')
            ->where('c.organization = :organization')
            ->andWhere('c.series IS NULL')
            ->setParameter('organization', $organization)
            ->orderBy('c.name')
            ->getQuery()
            ->getResult();

        return $competitions;
    }
}
