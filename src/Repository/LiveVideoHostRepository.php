<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;

use SpeedPuzzling\Web\Entity\LiveVideoHost;

readonly final class LiveVideoHostRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function of(string $competitionId, string $playerId): null|LiveVideoHost
    {
        return $this->entityManager->getRepository(LiveVideoHost::class)->findOneBy([
            'competition' => strtolower($competitionId),
            'player' => strtolower($playerId),
        ]);
    }

    public function save(LiveVideoHost $host): void
    {
        $this->entityManager->persist($host);
    }
}
