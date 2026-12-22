<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundRegistration;
use SpeedPuzzling\Web\Value\RegistrationStatus;

readonly final class CompetitionRoundRegistrationRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return array<string, CompetitionRoundRegistration> round id => what the person asked for there (cancelled ones too)
     */
    public function ofParticipant(CompetitionParticipant $participant): array
    {
        $registrations = [];

        foreach ($this->entityManager->getRepository(CompetitionRoundRegistration::class)->findBy(['participant' => $participant]) as $registration) {
            $registrations[$registration->round->id->toString()] = $registration;
        }

        return $registrations;
    }

    public function getOrCreate(CompetitionParticipant $participant, CompetitionRound $round): CompetitionRoundRegistration
    {
        $registration = $this->entityManager->getRepository(CompetitionRoundRegistration::class)->findOneBy([
            'participant' => $participant,
            'round' => $round,
        ]);

        if ($registration === null) {
            $registration = new CompetitionRoundRegistration(Uuid::uuid7(), $participant, $round);
            $this->entityManager->persist($registration);
        }

        return $registration;
    }

    /**
     * Everybody of the event stored as waiting for a round - removed people's too (a removed row can come back).
     *
     * @param null|list<string> $participantIds only of these people
     * @return list<CompetitionRoundRegistration>
     */
    public function waitingOfCompetition(string $competitionId, null|array $participantIds = null): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('registration', 'participant')
            ->from(CompetitionRoundRegistration::class, 'registration')
            ->innerJoin('registration.participant', 'participant')
            ->where('participant.competition = :competitionId')
            ->andWhere('registration.status = :waitlisted')
            ->setParameter('competitionId', $competitionId)
            ->setParameter('waitlisted', RegistrationStatus::Waitlisted);

        if ($participantIds !== null) {
            $queryBuilder->andWhere('participant.id IN (:participantIds)')->setParameter('participantIds', $participantIds);
        }

        /** @var list<CompetitionRoundRegistration> $registrations */
        $registrations = $queryBuilder->getQuery()->getResult();

        return $registrations;
    }

    /** Somebody asked for the round and did not cancel - with a place in it or waiting */
    public function isAskedFor(CompetitionRound $round): bool
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(registration.id)')
            ->from(CompetitionRoundRegistration::class, 'registration')
            ->innerJoin('registration.participant', 'participant')
            ->where('registration.round = :round')
            ->andWhere('registration.status IS NOT NULL')
            ->andWhere('participant.deletedAt IS NULL')
            ->setParameter('round', $round)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }
}
