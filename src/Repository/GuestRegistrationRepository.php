<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;
use SpeedPuzzling\Web\Value\OnlineToken;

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

    public function findByToken(string $token): null|GuestRegistration
    {
        return OnlineToken::looksValid($token)
            ? $this->entityManager->getRepository(GuestRegistration::class)->findOneBy(['token' => $token])
            : null;
    }

    public function findOfParticipant(string $participantId): null|GuestRegistration
    {
        return $this->entityManager->getRepository(GuestRegistration::class)->findOneBy(['participant' => $participantId]);
    }

    /**
     * @return list<GuestRegistration> made at the event with this (canonical) address
     */
    public function ofAddress(string $competitionId, string $email): array
    {
        return $this->entityManager->getRepository(GuestRegistration::class)->findBy(['competition' => $competitionId, 'email' => $email]);
    }

    /**
     * @return list<GuestRegistration>
     */
    public function unconfirmedRequestedBefore(DateTimeImmutable $before, int $limit): array
    {
        /** @var list<GuestRegistration> $registrations */
        $registrations = $this->entityManager->createQueryBuilder()
            ->select('registration')
            ->from(GuestRegistration::class, 'registration')
            ->where('registration.participant IS NULL')
            ->andWhere('registration.requestedAt <= :before')
            ->setParameter('before', $before)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $registrations;
    }
}
