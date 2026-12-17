<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\ProfileHiddenResultPhotos;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;

/**
 * Write side of "Hide from my profile" (docs/features/result-photos.md) - removing a hide never touches the result
 */
readonly final class ProfileHiddenResultPhotosRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findOne(Player $player, PuzzleSolvingTime $result): null|ProfileHiddenResultPhotos
    {
        return $this->entityManager->getRepository(ProfileHiddenResultPhotos::class)->findOneBy([
            'player' => $player,
            'puzzleSolvingTime' => $result,
        ]);
    }

    public function save(ProfileHiddenResultPhotos $hidden): void
    {
        $this->entityManager->persist($hidden);
    }

    public function delete(ProfileHiddenResultPhotos $hidden): void
    {
        $this->entityManager->remove($hidden);
    }
}
