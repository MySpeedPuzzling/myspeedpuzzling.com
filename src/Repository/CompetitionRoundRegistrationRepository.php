<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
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

    public function save(CompetitionRoundRegistration $registration): void
    {
        $this->entityManager->persist($registration);
    }

    /**
     * @return array<string, array<string, CompetitionRoundRegistration>> participant id => round id => registration, cancelled
     *     ones too
     */
    public function ofCompetition(Competition $competition): array
    {
        /** @var list<CompetitionRoundRegistration> $registrations */
        $registrations = $this->entityManager->createQueryBuilder()
            ->select('registration', 'participant')
            ->from(CompetitionRoundRegistration::class, 'registration')
            ->innerJoin('registration.participant', 'participant')
            ->where('participant.competition = :competition')
            ->setParameter('competition', $competition->id->toString())
            ->getQuery()
            ->getResult();
        $people = [];

        foreach ($registrations as $registration) {
            $people[$registration->participant->id->toString()][$registration->round->id->toString()] = $registration;
        }

        return $people;
    }

    /**
     * @param list<CompetitionRound> $rounds
     * @return list<CompetitionRoundRegistration>
     */
    public function waitingInRounds(array $rounds): array
    {
        /** @var list<CompetitionRoundRegistration> $registrations */
        $registrations = $this->entityManager->createQueryBuilder()
            ->select('registration', 'participant')
            ->from(CompetitionRoundRegistration::class, 'registration')
            ->innerJoin('registration.participant', 'participant')
            ->where('registration.round IN (:roundIds)')
            ->andWhere('registration.status = :waitlisted')
            ->setParameter('roundIds', array_values(array_unique(array_map(static fn (CompetitionRound $round): string => $round->id->toString(), $rounds))))
            ->setParameter('waitlisted', RegistrationStatus::Waitlisted)
            ->getQuery()
            ->getResult();

        return $registrations;
    }

    /**
     * What people going or waiting have in the round - not the cancelled ones, not of removed people
     *
     * @return list<CompetitionRoundRegistration>
     */
    public function askedIn(CompetitionRound $round): array
    {
        /** @var list<CompetitionRoundRegistration> $registrations */
        $registrations = $this->entityManager->createQueryBuilder()
            ->select('registration', 'participant')
            ->from(CompetitionRoundRegistration::class, 'registration')
            ->innerJoin('registration.participant', 'participant')
            ->where('registration.round = :round')
            ->andWhere('registration.status IS NOT NULL')
            ->andWhere('participant.deletedAt IS NULL')
            ->setParameter('round', $round)
            ->getQuery()
            ->getResult();

        return $registrations;
    }

    /**
     * Everybody of the event stored as waiting for a round - removed people's too (a removed row can come back).
     *
     * @return list<CompetitionRoundRegistration>
     */
    public function waitingOfCompetition(string $competitionId): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('registration', 'participant')
            ->from(CompetitionRoundRegistration::class, 'registration')
            ->innerJoin('registration.participant', 'participant')
            ->where('participant.competition = :competitionId')
            ->andWhere('registration.status = :waitlisted')
            ->setParameter('competitionId', $competitionId)
            ->setParameter('waitlisted', RegistrationStatus::Waitlisted);

        /** @var list<CompetitionRoundRegistration> $registrations */
        $registrations = $queryBuilder->getQuery()->getResult();

        return $registrations;
    }

    /**
     * Paid, but in the round no more: the organiser took them out of it
     *
     * @param list<CompetitionParticipant> $participants
     *
     * @return array<string, list<CompetitionRoundRegistration>> participant id => registrations, the first paid first
     */
    public function paidWithoutPlace(array $participants): array
    {
        if ($participants === []) {
            return [];
        }

        /** @var list<CompetitionRoundRegistration> $registrations */
        $registrations = $this->entityManager->createQueryBuilder()
            ->select('registration')
            ->from(CompetitionRoundRegistration::class, 'registration')
            ->where('registration.participant IN (:participantIds)')
            ->andWhere('registration.status = :paid')
            ->andWhere('NOT EXISTS (SELECT 1 FROM ' . CompetitionParticipantRound::class . ' entry WHERE entry.participant = registration.participant AND entry.round = registration.round)')
            ->setParameter('participantIds', array_map(static fn (CompetitionParticipant $participant): string => $participant->id->toString(), $participants))
            ->setParameter('paid', RegistrationStatus::Paid)
            ->orderBy('registration.paidAt', 'ASC')
            ->addOrderBy('registration.id', 'ASC')
            ->getQuery()
            ->getResult();
        $people = [];

        foreach ($registrations as $registration) {
            $people[$registration->participant->id->toString()][] = $registration;
        }

        return $people;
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
