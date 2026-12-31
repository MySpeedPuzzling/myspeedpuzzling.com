<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\CompetitionTeamWish;

readonly final class CompetitionTeamWishRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $id): null|CompetitionTeamWish
    {
        return Uuid::isValid($id) ? $this->entityManager->find(CompetitionTeamWish::class, $id) : null;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, CompetitionTeamWish>
     */
    public function byIds(array $ids): array
    {
        $wishes = [];

        foreach ($ids === [] ? [] : $this->entityManager->getRepository(CompetitionTeamWish::class)->findBy(['id' => $ids]) as $wish) {
            $wishes[$wish->id->toString()] = $wish;
        }

        return $wishes;
    }

    /**
     * @return list<CompetitionTeamWish> also those that are over, the oldest first
     */
    public function ofTeam(CompetitionTeam $team): array
    {
        return $this->entityManager->getRepository(CompetitionTeamWish::class)->findBy(['team' => $team], ['askedAt' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @return list<CompetitionTeamWish> where this account is asked for by that one, at the event
     */
    public function ofPlayerAskedForBy(string $competitionId, string $playerId, string $askerId): array
    {
        /** @var list<CompetitionTeamWish> */
        return $this->entityManager->createQueryBuilder()
            ->select('wish')
            ->from(CompetitionTeamWish::class, 'wish')
            ->innerJoin('wish.askedBy', 'asker')
            ->where('asker.competition = :competitionId')
            ->andWhere('asker.player = :askerId')
            ->andWhere('wish.player = :playerId')
            ->setParameter('competitionId', $competitionId)
            ->setParameter('askerId', $askerId)
            ->setParameter('playerId', $playerId)
            ->getQuery()
            ->getResult();
    }

    public function save(CompetitionTeamWish $wish): void
    {
        $this->entityManager->persist($wish);
    }

    public function delete(CompetitionTeamWish $wish): void
    {
        $this->entityManager->remove($wish);
    }
}
