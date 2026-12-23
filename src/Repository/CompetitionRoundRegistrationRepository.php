<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundRegistration;

readonly final class CompetitionRoundRegistrationRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(CompetitionRoundRegistration $registration): void
    {
        $this->entityManager->persist($registration);
    }

    public function delete(CompetitionRoundRegistration $registration): void
    {
        $this->entityManager->remove($registration);
    }

    /**
     * @param list<CompetitionParticipant> $participants
     *
     * @return array<string, list<CompetitionRoundRegistration>> participant id => everything noted of them, payments without
     *     a round too
     */
    public function ofParticipants(array $participants): array
    {
        if ($participants === []) {
            return [];
        }

        return self::byPerson($this->withPeople()
            ->where('registration.participant IN (:participantIds)')
            ->setParameter('participantIds', array_map(static fn (CompetitionParticipant $participant): string => $participant->id->toString(), $participants)));
    }

    /**
     * @return array<string, list<CompetitionRoundRegistration>> participant id => registrations - removed people's too (they
     *     can come back)
     */
    public function ofCompetition(Competition $competition): array
    {
        return self::byPerson($this->withPeople()
            ->where('participant.competition = :competition')
            ->setParameter('competition', $competition->id->toString()));
    }

    /**
     * @return list<CompetitionRoundRegistration> removed people's too
     */
    public function ofRound(CompetitionRound $round): array
    {
        /** @var list<CompetitionRoundRegistration> $registrations */
        $registrations = $this->withPeople()
            ->where('registration.round = :round')
            ->setParameter('round', $round->id->toString())
            ->getQuery()
            ->getResult();

        return $registrations;
    }

    /**
     * Everybody with a turn in the queue of one of the rounds - also where it rests under a place
     *
     * @param non-empty-list<CompetitionRound> $rounds
     *
     * @return list<CompetitionRoundRegistration>
     */
    public function waitingInRounds(array $rounds): array
    {
        /** @var list<CompetitionRoundRegistration> $registrations */
        $registrations = $this->withPeople()
            ->where('registration.round IN (:roundIds)')
            ->andWhere('registration.waitingSince IS NOT NULL')
            ->setParameter('roundIds', array_values(array_unique(array_map(static fn (CompetitionRound $round): string => $round->id->toString(), $rounds))))
            ->getQuery()
            ->getResult();

        return $registrations;
    }

    /** Somebody waits for the round or paid for it - whoever has a place in it has an entry */
    public function isAskedFor(CompetitionRound $round): bool
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(registration.id)')
            ->from(CompetitionRoundRegistration::class, 'registration')
            ->innerJoin('registration.participant', 'participant')
            ->where('registration.round = :round')
            ->andWhere('registration.waitingSince IS NOT NULL OR registration.paidAt IS NOT NULL')
            ->andWhere('participant.deletedAt IS NULL')
            ->setParameter('round', $round->id->toString())
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    private function withPeople(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('registration', 'participant')
            ->from(CompetitionRoundRegistration::class, 'registration')
            ->innerJoin('registration.participant', 'participant');
    }

    /**
     * @return array<string, list<CompetitionRoundRegistration>>
     */
    private static function byPerson(QueryBuilder $queryBuilder): array
    {
        /** @var list<CompetitionRoundRegistration> $registrations */
        $registrations = $queryBuilder->getQuery()->getResult();
        $people = [];

        foreach ($registrations as $registration) {
            $people[$registration->participant->id->toString()][] = $registration;
        }

        return $people;
    }
}
