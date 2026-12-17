<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\OnlinePairingCode;

readonly final class OnlinePairingCodeRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The code not used and not expired, locked until the transaction ends - two devices typing it at the same moment:
     * the second waits, then finds it used (Postgres re-checks the condition on the locked row)
     */
    public function findUsableForUpdate(string $codeHash, DateTimeImmutable $now): null|OnlinePairingCode
    {
        /** @var null|OnlinePairingCode $code */
        $code = $this->entityManager->createQueryBuilder()
            ->select('code')
            ->from(OnlinePairingCode::class, 'code')
            ->where('code.codeHash = :codeHash')
            ->andWhere('code.usedAt IS NULL')
            ->andWhere('code.expiresAt > :now')
            ->setParameter('codeHash', $codeHash)
            ->setParameter('now', $now)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $code;
    }

    public function existsWithHash(string $codeHash): bool
    {
        return $this->entityManager->getConnection()->fetchOne('SELECT 1 FROM online_pairing_code WHERE code_hash = :codeHash', ['codeHash' => $codeHash]) !== false;
    }

    public function save(OnlinePairingCode $code): void
    {
        $this->entityManager->persist($code);
    }

    public function delete(OnlinePairingCode $code): void
    {
        $this->entityManager->remove($code);
    }
}
