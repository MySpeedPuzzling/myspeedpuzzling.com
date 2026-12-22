<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\AdminTwoFactor;

readonly final class AdminTwoFactorRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(AdminTwoFactor $adminTwoFactor): void
    {
        $this->entityManager->persist($adminTwoFactor);
    }

    public function delete(AdminTwoFactor $adminTwoFactor): void
    {
        $this->entityManager->remove($adminTwoFactor);
    }

    public function findByUserId(string $userId): null|AdminTwoFactor
    {
        return $this->find($userId, null);
    }

    /**
     * Locked and read fresh: two requests with the same code must not both pass
     */
    public function findByUserIdForUpdate(string $userId): null|AdminTwoFactor
    {
        return $this->find($userId, LockMode::PESSIMISTIC_WRITE);
    }

    /**
     * @param null|LockMode::PESSIMISTIC_WRITE $lockMode
     */
    private function find(string $userId, null|LockMode $lockMode): null|AdminTwoFactor
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('admin_two_factor')
            ->from(AdminTwoFactor::class, 'admin_two_factor')
            ->join('admin_two_factor.userAccount', 'user_account')
            ->where('user_account.userId = :userId')
            ->setParameter('userId', $userId)
            ->getQuery();

        if ($lockMode !== null) {
            $query->setLockMode($lockMode);
            $query->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true);
        }

        $adminTwoFactor = $query->getOneOrNullResult();
        assert($adminTwoFactor === null || $adminTwoFactor instanceof AdminTwoFactor);

        return $adminTwoFactor;
    }
}
