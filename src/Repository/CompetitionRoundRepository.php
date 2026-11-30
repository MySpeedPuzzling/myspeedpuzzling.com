<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;

readonly final class CompetitionRoundRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws CompetitionRoundNotFound
     */
    public function get(string $roundId): CompetitionRound
    {
        if (!Uuid::isValid($roundId)) {
            throw new CompetitionRoundNotFound();
        }

        $round = $this->entityManager->find(CompetitionRound::class, $roundId);

        return $round ?? throw new CompetitionRoundNotFound();
    }

    /**
     * The round with its competition in one statement - for a reader that needs the competition's settings and must not
     * pay a statement of its own for them (RecordRoundResultsHandler: time proposals on or off).
     *
     * @throws CompetitionRoundNotFound
     */
    public function getWithCompetition(string $roundId): CompetitionRound
    {
        if (!Uuid::isValid($roundId)) {
            throw new CompetitionRoundNotFound();
        }

        $round = $this->entityManager->createQueryBuilder()
            ->select('r', 'c')
            ->from(CompetitionRound::class, 'r')
            ->innerJoin('r.competition', 'c')
            ->where('r.id = :id')
            ->setParameter('id', strtolower($roundId))
            ->getQuery()
            ->getOneOrNullResult();

        return $round instanceof CompetitionRound ? $round : throw new CompetitionRoundNotFound();
    }

    /**
     * The competition's rounds, by start
     *
     * @return list<CompetitionRound>
     */
    public function ofCompetition(Competition $competition): array
    {
        /** @var list<CompetitionRound> $rounds */
        $rounds = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(CompetitionRound::class, 'r')
            ->where('r.competition = :competition')
            ->setParameter('competition', $competition)
            ->addOrderBy('r.startsAt')
            ->addOrderBy('r.id')
            ->getQuery()
            ->getResult();

        return $rounds;
    }

    /**
     * Locks the round's row until the transaction ends and reads it again - a decision about it (a player's typed time
     * limit, RoundTimeLimitFromResult) is made on what it is now, after any other writer of it committed (the organiser's
     * round edit locks it too, SecretPuzzleHides::lockRoundsForChange()).
     */
    public function lockForUpdate(CompetitionRound $round): void
    {
        $this->entityManager->refresh($round, LockMode::PESSIMISTIC_WRITE);
    }

    public function save(CompetitionRound $round): void
    {
        $this->entityManager->persist($round);
    }

    public function delete(CompetitionRound $round): void
    {
        $this->entityManager->remove($round);
    }
}
