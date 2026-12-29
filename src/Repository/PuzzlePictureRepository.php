<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzlePicture;
use SpeedPuzzling\Web\Value\PuzzlePictureKind;

/**
 * For what changes a puzzle's pictures. A page reads them through GetPuzzlePictures, which knows when they are secret.
 */
readonly final class PuzzlePictureRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $pictureId): null|PuzzlePicture
    {
        return Uuid::isValid($pictureId) ? $this->entityManager->find(PuzzlePicture::class, $pictureId) : null;
    }

    public function findBox(Puzzle $puzzle): null|PuzzlePicture
    {
        return $this->entityManager->getRepository(PuzzlePicture::class)->findOneBy(['puzzle' => $puzzle, 'kind' => PuzzlePictureKind::Box]);
    }

    /**
     * @return list<PuzzlePicture> The box first, then the further ones in their order
     */
    public function ofPuzzle(Puzzle $puzzle): array
    {
        return $this->entityManager->getRepository(PuzzlePicture::class)->findBy(['puzzle' => $puzzle], ['kind' => 'ASC', 'position' => 'ASC', 'id' => 'ASC']);
    }

    public function save(PuzzlePicture $picture): void
    {
        $this->entityManager->persist($picture);
    }

    public function delete(PuzzlePicture $picture): void
    {
        $this->entityManager->remove($picture);
    }
}
