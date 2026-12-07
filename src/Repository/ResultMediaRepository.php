<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\AbstractQuery;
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

    public function delete(ResultMedia $media): void
    {
        $this->entityManager->remove($media);
    }

    /**
     * The "Show to others" decision of a result without loading its row - for a result about to be deleted, whose
     * managed row would point the unit of work at a removed entity (KeepDuplicateCopyHandler). Null = no row.
     */
    public function photosPublicOf(PuzzleSolvingTime $solvingTime): null|bool
    {
        $value = $this->entityManager->createQueryBuilder()
            ->select('media.photosPublic')
            ->from(ResultMedia::class, 'media')
            ->where('media.puzzleSolvingTime = :solvingTime')
            ->setParameter('solvingTime', $solvingTime->id)
            ->getQuery()
            ->getOneOrNullResult(AbstractQuery::HYDRATE_SINGLE_SCALAR);

        return $value === null ? null : (bool) $value;
    }

    public function ofSolvingTime(PuzzleSolvingTime $solvingTime): null|ResultMedia
    {
        return $this->entityManager->find(ResultMedia::class, $solvingTime->id);
    }
}
