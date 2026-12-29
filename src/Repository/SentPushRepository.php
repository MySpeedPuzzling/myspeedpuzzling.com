<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\SentPush;

readonly final class SentPushRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $id): null|SentPush
    {
        return $this->entityManager->find(SentPush::class, $id);
    }

    public function save(SentPush $push): void
    {
        $this->entityManager->persist($push);
    }

    /**
     * Has any of these bell rows been pushed since it was last told (Notification::$notifiedAt)?
     *
     * @param list<string> $notificationIds
     */
    public function isAnyPushed(string $playerId, array $notificationIds): bool
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(push.id)')
            ->from(SentPush::class, 'push')
            ->join(Notification::class, 'notification', Join::WITH, 'notification.id = push.notificationId')
            ->where('push.player = :player')
            ->andWhere('AMONG_UUIDS(push.notificationId, :notificationIds) = true')
            ->andWhere('push.sentAt >= notification.notifiedAt')
            ->setParameter('player', $playerId)
            ->setParameter('notificationIds', AmongUuidsFunction::listOf($notificationIds))
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }
}
