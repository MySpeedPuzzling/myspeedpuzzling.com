<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\PendingReferral;

readonly final class PendingReferralRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findByPlayerId(string $playerId): null|PendingReferral
    {
        return $this->entityManager->getRepository(PendingReferral::class)->findOneBy(['player' => $playerId]);
    }

    public function save(PendingReferral $pendingReferral): void
    {
        $this->entityManager->persist($pendingReferral);
    }

    public function delete(PendingReferral $pendingReferral): void
    {
        $this->entityManager->remove($pendingReferral);
    }
}
