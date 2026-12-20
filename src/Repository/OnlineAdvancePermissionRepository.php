<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvancePermission;

/**
 * Who may solve a round in advance (docs/features/online-competitions/venue-parts.md §7)
 */
readonly final class OnlineAdvancePermissionRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $roundId, string $participantId): null|OnlineAdvancePermission
    {
        if (!Uuid::isValid($roundId) || !Uuid::isValid($participantId)) {
            return null;
        }

        return $this->entityManager->getRepository(OnlineAdvancePermission::class)->findOneBy([
            'round' => strtolower($roundId),
            'participant' => strtolower($participantId),
        ]);
    }

    /**
     * @return list<OnlineAdvancePermission>
     */
    public function ofRound(string $roundId): array
    {
        if (!Uuid::isValid($roundId)) {
            return [];
        }

        return $this->entityManager->getRepository(OnlineAdvancePermission::class)->findBy(['round' => strtolower($roundId)]);
    }

    public function save(OnlineAdvancePermission $permission): void
    {
        $this->entityManager->persist($permission);
    }

    public function delete(OnlineAdvancePermission $permission): void
    {
        $this->entityManager->remove($permission);
    }
}
