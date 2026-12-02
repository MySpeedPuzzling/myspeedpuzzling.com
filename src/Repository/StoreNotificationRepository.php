<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\StoreNotification;
use SpeedPuzzling\Web\Value\StoreKind;

readonly class StoreNotificationRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(StoreKind $store, string $notificationId): null|StoreNotification
    {
        return $this->entityManager->getRepository(StoreNotification::class)->findOneBy([
            'store' => $store,
            'notificationId' => $notificationId,
        ]);
    }

    public function save(StoreNotification $notification): void
    {
        $this->entityManager->persist($notification);
    }
}
