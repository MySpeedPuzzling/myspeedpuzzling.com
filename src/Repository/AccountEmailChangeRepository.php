<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\AccountEmailChange;
use SpeedPuzzling\Web\Entity\UserAccount;

readonly final class AccountEmailChangeRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(AccountEmailChange $accountEmailChange): void
    {
        $this->entityManager->persist($accountEmailChange);
    }

    public function findBySelector(string $selector): null|AccountEmailChange
    {
        return $this->entityManager->getRepository(AccountEmailChange::class)->findOneBy(['selector' => $selector]);
    }

    /**
     * An address that can still be put back is not free for another account: with an account of their own on it,
     * whoever took it away could make the undo fail
     */
    public function isHeldForAnotherAccount(string $email, DateTimeImmutable $now, null|UserAccount $userAccount = null): bool
    {
        foreach ($this->entityManager->getRepository(AccountEmailChange::class)->findBy(['previousEmail' => $email]) as $change) {
            if ($change->isOver($now) === false && $change->userAccount !== $userAccount) {
                return true;
            }
        }

        return false;
    }

    /**
     * An undo ends itself and what was changed after it - never an earlier one, which belongs to an older address
     */
    public function removeSince(AccountEmailChange $undone): void
    {
        foreach ($this->entityManager->getRepository(AccountEmailChange::class)->findBy(['userAccount' => $undone->userAccount]) as $change) {
            if ($change->changedAt >= $undone->changedAt) {
                $this->entityManager->remove($change);
            }
        }
    }

    /**
     * A bulk DELETE: rows of any number of accounts that nobody needs loaded
     */
    public function removeOverBefore(DateTimeImmutable $before): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(AccountEmailChange::class, 'account_email_change')
            ->where('account_email_change.undoableUntil <= :before')
            ->setParameter('before', $before)
            ->getQuery()
            ->execute();
    }
}
