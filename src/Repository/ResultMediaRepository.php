<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\ResultMedia;

/**
 * Write side of what a result shows to others (docs/features/result-photos.md). Read side: ResultPhotosVisibility.
 */
readonly final class ResultMediaRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(ResultMedia $media): void
    {
        $this->entityManager->persist($media);
    }

    public function ofSolvingTime(PuzzleSolvingTime $solvingTime): null|ResultMedia
    {
        return $this->entityManager->find(ResultMedia::class, $solvingTime->id);
    }
}
