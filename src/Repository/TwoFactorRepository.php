<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\TwoFactor;

readonly final class TwoFactorRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(TwoFactor $twoFactor): void
    {
        $this->entityManager->persist($twoFactor);
    }

    public function delete(TwoFactor $twoFactor): void
    {
        $this->entityManager->remove($twoFactor);
    }

    public function findByUserId(string $userId): null|TwoFactor
    {
        return $this->find($userId, null);
    }

    /**
     * Locked and read fresh: two requests with the same code must not both pass
     */
    public function findByUserIdForUpdate(string $userId): null|TwoFactor
    {
        return $this->find($userId, LockMode::PESSIMISTIC_WRITE);
    }

    /**
     * @param null|LockMode::PESSIMISTIC_WRITE $lockMode
     */
    private function find(string $userId, null|LockMode $lockMode): null|TwoFactor
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('admin_two_factor')
            ->from(TwoFactor::class, 'admin_two_factor')
            ->join('admin_two_factor.userAccount', 'user_account')
            ->where('user_account.userId = :userId')
            ->setParameter('userId', $userId)
            ->getQuery();

        if ($lockMode !== null) {
            $query->setLockMode($lockMode);
            $query->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true);
        }

        $twoFactor = $query->getOneOrNullResult();
        assert($twoFactor === null || $twoFactor instanceof TwoFactor);

        return $twoFactor;
    }
}
