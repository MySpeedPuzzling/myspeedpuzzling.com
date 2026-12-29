<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;

readonly final class OnlineRoundRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws OnlineRoundNotFound
     */
    public function get(string $onlineRoundId): OnlineRound
    {
        if (!Uuid::isValid($onlineRoundId)) {
            throw new OnlineRoundNotFound();
        }

        $onlineRound = $this->entityManager->find(OnlineRound::class, $onlineRoundId);

        return $onlineRound ?? throw new OnlineRoundNotFound();
    }

    /**
     * The online timing of a round - null for a round that does not use it.
     */
    public function ofRound(string $roundId): null|OnlineRound
    {
        if (!Uuid::isValid($roundId)) {
            return null;
        }

        /** @var null|OnlineRound $onlineRound */
        $onlineRound = $this->entityManager->createQueryBuilder()
            ->select('online_round', 'round')
            ->from(OnlineRound::class, 'online_round')
            ->innerJoin('online_round.round', 'round')
            ->where('round.id = :roundId')
            ->setParameter('roundId', $roundId)
            ->getQuery()
            ->getOneOrNullResult();

        return $onlineRound;
    }

    /**
     * Those of the given rounds that use online timing - one statement
     *
     * @param list<string> $roundIds
     *
     * @return list<OnlineRound>
     */
    public function ofRounds(array $roundIds): array
    {
        $roundIds = array_values(array_filter($roundIds, Uuid::isValid(...)));

        if ($roundIds === []) {
            return [];
        }

        /** @var list<OnlineRound> $onlineRounds */
        $onlineRounds = $this->entityManager->createQueryBuilder()
            ->select('online_round', 'round')
            ->from(OnlineRound::class, 'online_round')
            ->innerJoin('online_round.round', 'round')
            ->where('round.id IN (:ids)')
            ->setParameter('ids', $roundIds)
            ->getQuery()
            ->getResult();

        return $onlineRounds;
    }

    /**
     * The round of the series that got its online timing last - what the rest of the season is proposed
     */
    public function lastSetUpOfSeries(string $seriesId): null|OnlineRound
    {
        if (!Uuid::isValid($seriesId)) {
            return null;
        }

        /** @var null|OnlineRound $onlineRound */
        $onlineRound = $this->entityManager->createQueryBuilder()
            ->select('online_round', 'round', 'competition')
            ->from(OnlineRound::class, 'online_round')
            ->innerJoin('online_round.round', 'round')
            ->innerJoin('round.competition', 'competition')
            ->where('competition.series = :seriesId')
            ->setParameter('seriesId', $seriesId)
            ->orderBy('online_round.enabledAt', 'DESC')
            // Ids are version 7: the later one of the same second
            ->addOrderBy('online_round.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $onlineRound;
    }

    /**
     * The round behind a private address for solving in advance (venue-parts.md §7) - null for a renewed one
     */
    public function ofAdvanceToken(string $token): null|OnlineRound
    {
        return $this->entityManager->getRepository(OnlineRound::class)->findOneBy(['advanceToken' => $token]);
    }

    /**
     * Every round of the competition that uses online timing, by start - with the rounds and their puzzles in the same
     * statement (a participant's state names the round's piece count).
     *
     * @return list<OnlineRound>
     */
    public function ofCompetition(string $competitionId): array
    {
        if (!Uuid::isValid($competitionId)) {
            return [];
        }

        /** @var list<OnlineRound> $onlineRounds */
        $onlineRounds = $this->entityManager->createQueryBuilder()
            ->select('online_round', 'round', 'round_puzzle', 'puzzle')
            ->from(OnlineRound::class, 'online_round')
            ->innerJoin('online_round.round', 'round')
            ->leftJoin('round.roundPuzzles', 'round_puzzle')
            ->leftJoin('round_puzzle.puzzle', 'puzzle')
            ->where('round.competition = :competitionId')
            ->setParameter('competitionId', $competitionId)
            ->orderBy('round.startsAt', 'ASC')
            ->addOrderBy('round.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $onlineRounds;
    }

    /**
     * Which of these events have an online round
     *
     * @param list<string> $competitionIds
     * @return array<string, true> by competition id
     */
    public function withOnlineTimingAmong(array $competitionIds): array
    {
        if ($competitionIds === []) {
            return [];
        }

        /** @var list<array{id: UuidInterface}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT competition.id AS id')
            ->from(OnlineRound::class, 'onlineRound')
            ->innerJoin('onlineRound.round', 'round')
            ->innerJoin('round.competition', 'competition')
            ->where('competition.id IN (:competitionIds)')
            ->setParameter('competitionIds', $competitionIds)
            ->getQuery()
            ->getResult();

        return array_fill_keys(array_map(static fn (array $row): string => $row['id']->toString(), $rows), true);
    }

    public function save(OnlineRound $onlineRound): void
    {
        $this->entityManager->persist($onlineRound);
    }

    public function delete(OnlineRound $onlineRound): void
    {
        $this->entityManager->remove($onlineRound);
    }
}
