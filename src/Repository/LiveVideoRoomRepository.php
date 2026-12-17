<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\LiveVideoRoom;

readonly final class LiveVideoRoomRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function ofScope(string $scope): null|LiveVideoRoom
    {
        return $this->entityManager->getRepository(LiveVideoRoom::class)->findOneBy(['scope' => $scope]);
    }

    public function find(string $roomId): null|LiveVideoRoom
    {
        return $this->entityManager->find(LiveVideoRoom::class, $roomId);
    }

    /**
     * For writing a row that points at the room: read from the database and kept there until the transaction ends
     */
    public function findForShare(string $roomId): null|LiveVideoRoom
    {
        $room = $this->entityManager->createQueryBuilder()
            ->select('room')
            ->from(LiveVideoRoom::class, 'room')
            ->where('room.id = :id')
            ->setParameter('id', $roomId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->getOneOrNullResult();

        return $room instanceof LiveVideoRoom ? $room : null;
    }

    public function delete(LiveVideoRoom $room): void
    {
        $this->entityManager->remove($room);
    }

    public function save(LiveVideoRoom $room): void
    {
        $this->entityManager->persist($room);
    }
}
