<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;

readonly final class GuestRegistrationRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(GuestRegistration $registration): void
    {
        $this->entityManager->persist($registration);
    }

    public function delete(GuestRegistration $registration): void
    {
        $this->entityManager->remove($registration);
    }

    /**
     * @throws GuestRegistrationNotFound
     */
    public function get(string $id): GuestRegistration
    {
        return $this->entityManager->find(GuestRegistration::class, $id) ?? throw new GuestRegistrationNotFound();
    }

    public function findOfParticipant(string $participantId): null|GuestRegistration
    {
        return $this->entityManager->getRepository(GuestRegistration::class)->findOneBy(['participant' => $participantId]);
    }

    /**
     * Registered without an account and no account has it: only the link in their own e-mail, or the organiser, connects one -
     * never who the row was handed to by its name (the venue's door)
     */
    public function holdsForAGuest(CompetitionParticipant $participant): bool
    {
        return $participant->player === null && $this->findOfParticipant($participant->id->toString()) !== null;
    }

    /**
     * @return list<GuestRegistration> made at the event with this (canonical) address
     */
    public function ofAddress(string $competitionId, string $email): array
    {
        return $this->entityManager->getRepository(GuestRegistration::class)->findBy(['competition' => $competitionId, 'email' => $email]);
    }

    /**
     * A genuine bulk delete (CLAUDE.md exception): it runs without the locks of the events, so what makes a row deletable is
     * asked by the statement that deletes it - one read first and deleted by its id would take a request confirmed or sent
     * again in between with it.
     */
    public function deleteUnconfirmedRequestedBefore(DateTimeImmutable $before): int
    {
        /** @var int $deleted */
        $deleted = $this->entityManager->createQueryBuilder()
            ->delete(GuestRegistration::class, 'registration')
            ->where('registration.participant IS NULL')
            ->andWhere('registration.requestedAt <= :before')
            ->setParameter('before', $before)
            ->getQuery()
            ->execute();

        return $deleted;
    }
}
