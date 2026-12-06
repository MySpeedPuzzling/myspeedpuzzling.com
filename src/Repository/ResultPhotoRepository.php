<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\ResultPhoto;

/**
 * Write side of a result's photos 2-5 (docs/features/result-photos.md). Read side: ResultPhotoPaths::sqlColumn(), the
 * `extra_photos` the result queries aggregate.
 */
readonly final class ResultPhotoRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(ResultPhoto $photo): void
    {
        $this->entityManager->persist($photo);
    }

    public function delete(ResultPhoto $photo): void
    {
        $this->entityManager->remove($photo);
    }

    /**
     * @return list<ResultPhoto> in their order
     */
    public function ofSolvingTime(PuzzleSolvingTime $solvingTime): array
    {
        return $this->entityManager->getRepository(ResultPhoto::class)->findBy(
            ['puzzleSolvingTime' => $solvingTime],
            ['position' => 'ASC', 'createdAt' => 'ASC'],
        );
    }
}
