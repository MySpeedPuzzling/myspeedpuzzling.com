<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\ModerationPresence;
use SpeedPuzzling\Web\Value\EscalationSubject;

readonly final class ModerationPresenceRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(ModerationPresence $presence): void
    {
        $this->entityManager->persist($presence);
    }

    public function delete(ModerationPresence $presence): void
    {
        $this->entityManager->remove($presence);
    }

    public function findOf(string $playerId, EscalationSubject $subject, string $subjectId): null|ModerationPresence
    {
        return $this->entityManager->getRepository(ModerationPresence::class)->findOneBy([
            'player' => $playerId,
            'subject' => $subject,
            'subjectId' => $subjectId,
        ]);
    }

    /**
     * The player's rows not seen since $before - pages left without saying so (a closed laptop, a lost connection).
     *
     * @return list<ModerationPresence>
     */
    public function staleOf(string $playerId, DateTimeImmutable $before): array
    {
        /** @var list<ModerationPresence> $presences */
        $presences = $this->entityManager->createQueryBuilder()
            ->select('presence')
            ->from(ModerationPresence::class, 'presence')
            ->where('presence.player = :player')
            ->andWhere('presence.lastSeenAt < :before')
            ->setParameter('player', $playerId)
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult();

        return $presences;
    }
}
