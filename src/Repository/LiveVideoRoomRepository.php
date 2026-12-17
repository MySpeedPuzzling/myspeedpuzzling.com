<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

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

    public function save(LiveVideoRoom $room): void
    {
        $this->entityManager->persist($room);
    }
}
