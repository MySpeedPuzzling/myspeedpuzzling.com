<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\EanScanMiss;

readonly final class EanScanMissRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(EanScanMiss $miss): void
    {
        $this->entityManager->persist($miss);
    }

    /**
     * The player missed this code (normalized) since $since already - the same box scanned again is one miss.
     */
    public function existsSince(string $playerId, string $ean, DateTimeImmutable $since): bool
    {
        $found = $this->entityManager->createQueryBuilder()
            ->select('miss.id')
            ->from(EanScanMiss::class, 'miss')
            ->where('miss.player = :player')
            ->andWhere('miss.ean = :ean')
            ->andWhere('miss.scannedAt >= :since')
            ->setParameter('player', $playerId)
            ->setParameter('ean', $ean)
            ->setParameter('since', $since)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $found !== null;
    }
}
