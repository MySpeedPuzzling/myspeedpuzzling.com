<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\OnlineModerationAction;

readonly final class OnlineModerationActionRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(OnlineModerationAction $action): void
    {
        $this->entityManager->persist($action);
    }

    /**
     * The prune (PruneOnlineMessages): a genuine bulk delete of the log's lines older than the moment
     */
    public function deleteBefore(DateTimeImmutable $before): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->delete(OnlineModerationAction::class, 'action')
            ->where('action.happenedAt < :before')
            ->setParameter('before', $before)
            ->getQuery()
            ->execute();
    }
}
