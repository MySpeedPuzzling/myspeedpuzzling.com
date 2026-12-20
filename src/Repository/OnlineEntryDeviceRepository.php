<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineEntryDevice;

readonly final class OnlineEntryDeviceRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The devices of an online entry that compete in a pairing (none: the entry has one device), by device id
     *
     * @return list<OnlineEntryDevice>
     */
    public function ofOnlineEntry(string $onlineEntryId): array
    {
        if (!Uuid::isValid($onlineEntryId)) {
            return [];
        }

        /** @var list<OnlineEntryDevice> $devices */
        $devices = $this->entityManager->createQueryBuilder()
            ->select('device')
            ->from(OnlineEntryDevice::class, 'device')
            ->where('device.onlineEntry = :onlineEntryId')
            ->setParameter('onlineEntryId', strtolower($onlineEntryId))
            ->orderBy('device.deviceId', 'ASC')
            ->getQuery()
            ->getResult();

        return $devices;
    }

    public function save(OnlineEntryDevice $device): void
    {
        $this->entityManager->persist($device);
    }

    public function delete(OnlineEntryDevice $device): void
    {
        $this->entityManager->remove($device);
    }
}
