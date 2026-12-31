<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\PushDevice;

readonly final class PushDeviceRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $deviceId): null|PushDevice
    {
        return $this->entityManager->find(PushDevice::class, $deviceId);
    }

    public function findByInstallationId(string $installationId): null|PushDevice
    {
        return $this->entityManager->getRepository(PushDevice::class)->findOneBy(['installationId' => $installationId]);
    }

    public function findByToken(string $token): null|PushDevice
    {
        return $this->entityManager->getRepository(PushDevice::class)->findOneBy(['token' => $token]);
    }

    /**
     * @return list<PushDevice> newest registration first
     */
    public function findAllOfPlayer(string $playerId): array
    {
        /** @var list<PushDevice> */
        return $this->entityManager->getRepository(PushDevice::class)->findBy(['player' => $playerId], ['lastSeenAt' => 'DESC']);
    }

    /**
     * With their players, in one statement
     *
     * @param list<string> $ids
     * @return list<PushDevice>
     */
    public function findAllByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<PushDevice> */
        return $this->entityManager->createQuery('SELECT phone, player FROM ' . PushDevice::class . ' phone JOIN phone.player player WHERE phone.id IN (:ids) ORDER BY phone.id')
            ->setParameter('ids', $ids)
            ->getResult();
    }

    public function save(PushDevice $device): void
    {
        $this->entityManager->persist($device);
    }

    public function delete(PushDevice $device): void
    {
        $this->entityManager->remove($device);
    }
}
